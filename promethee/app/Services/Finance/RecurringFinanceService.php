<?php

namespace App\Services\Finance;

use App\Contracts\Service;
use App\Models\Airline;
use App\Models\Enums\ExpenseType;
use App\Models\Expense;
use App\Models\Journal;
use App\Models\JournalTransaction;
use App\Services\FinanceService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

/**
 * Process all of the daily expenses and charge them
 */
class RecurringFinanceService extends Service
{
    public function __construct(
        private readonly FinanceService $financeSvc
    ) {}

    /**
     * Determine the journal to charge to, otherwise, it's charged
     * to every airline journal
     *
     *
     * @return Journal[]
     */
    protected function findJournals(Expense $expense)
    {
        if ($expense->airline_id) {
            return Journal::where([
                'morphed_type' => Airline::class,
                'morphed_id'   => $expense->airline_id,
            ])
                ->get();
        }

        $airline_ids = Airline::get(['id'])->pluck('id')->all();

        return Journal::where(['morphed_type' => Airline::class])
            ->whereIn('morphed_id', $airline_ids)
            ->get();
    }

    /**
     * Get the name of the transaction group from the expense
     */
    protected function getMemoAndGroup(Expense $expense): array
    {
        $klass = 'Expense';
        if ($expense->ref_model) {
            $ref = explode('\\', (string) $expense->ref_model);
            $klass = end($ref);
            $obj = $expense->getReferencedObject();
        }

        if (empty($obj) && in_array($klass, ['Airport', 'Subfleet', 'Aircraft'], true)) {
            return [null, null];
        }

        if ($klass === 'Airport') {
            $memo = "Airport Expense: {$expense->name} ({$expense->ref_model_id})";
            $transaction_group = "Airport: {$expense->ref_model_id}";
        } elseif ($klass === 'Subfleet') {
            $memo = "Subfleet Expense: {$expense->name}";
            $transaction_group = "Subfleet: {$expense->name}";
        } elseif ($klass === 'Aircraft') {
            $memo = "Aircraft Expense: {$expense->name} ({$obj->name})";
            $transaction_group = "Aircraft: {$expense->name} ({$obj->name}-{$obj->registration})";
        } else {
            $memo = "Expense: {$expense->name}";
            $transaction_group = "Expense: {$expense->name}";
        }

        return [$memo, $transaction_group];
    }

    /**
     * Run all of the daily expense/financials
     *
     *
     * @throws \Prettus\Validator\Exceptions\ValidatorException
     */
    public function processExpenses(string $type = ExpenseType::DAILY): void
    {
        if (!in_array($type, [ExpenseType::DAILY, ExpenseType::MONTHLY], true)) {
            throw new \InvalidArgumentException('Unsupported recurring expense frequency');
        }

        $expenses = Expense::where(['type' => $type, 'active' => true])->get();
        $frequency = $type;

        $tag = 'expense_recurring';
        if ($type === ExpenseType::DAILY) {
            $tag = 'expenses_daily';
        } elseif ($type === ExpenseType::MONTHLY) {
            $tag = 'expenses_monthly';
        }

        /**
         * @var $expenses Expense[]
         */
        $period = Carbon::now('UTC');
        foreach ($expenses as $expense) {
            // Apply the expenses to the appropriate journals
            $journals = $this->findJournals($expense);
            foreach ($journals as $journal) {
                DB::transaction(function () use ($journal, $expense, $frequency, $tag, $period) {
                    $journal = Journal::query()->lockForUpdate()->findOrFail($journal->id);
                    // The expense may have been disabled or changed since the initial scan.
                    $expense = Expense::query()->find($expense->id);
                    if (!$expense || !$expense->active || $expense->type !== $frequency
                        || ($expense->airline_id && (string) $expense->airline_id !== (string) $journal->morphed_id)) {
                        return;
                    }
                    $amount = $expense->amount;

                    // Has this expense already been charged? Check
                    // against this specific journal, on today
                    $w = [
                        'journal_id'   => $journal->id,
                        'ref_model'    => Expense::class,
                        'ref_model_id' => $expense->id,
                    ];

                    $ref = explode('\\', (string) $expense->ref_model);
                    $referenceType = end($ref);

                    $existing = JournalTransaction::where($w);
                    if ($frequency === ExpenseType::MONTHLY) {
                        $existing->whereYear('post_date', $period->year)
                            ->whereMonth('post_date', $period->month);
                    } else {
                        $existing->whereDate('post_date', $period->toDateString());
                    }
                    $found = $existing->lockForUpdate()->first(['id']);

                    if ($found !== null) {
                        Log::info('Expense "'.$expense->name.'" already charged for this period, skipping');

                        return;
                    }

                    [$memo, $ta_group] = $this->getMemoAndGroup($expense);
                    if (empty($memo) || empty($ta_group)) {
                        return;
                    }

                    // Determine if this object actually belongs to this airline or not
                    if ($referenceType === 'Subfleet' || $referenceType === 'Aircraft') {
                        $ref_model = $expense->ref_model()->with('airline')->first();
                        if (!$ref_model?->airline || (string) $ref_model->airline->id !== (string) $journal->morphed_id) {
                            Log::info(
                                $referenceType.' id '.$expense->ref_model_id.' does not belong to airline id '.$expense->airline_id.', skipping expense "'.$expense->name.'"'
                            );

                            return;
                        }
                    }

                    $this->financeSvc->debitFromJournal(
                        $journal,
                        Money::createFromAmount($amount),
                        $expense,
                        $memo,
                        $ta_group,
                        $tag,
                        $period
                    );

                    Log::info('Expense memo: "'.$memo.'"; group: "'.$ta_group.'" charged!');
                });
            }
        }
    }
}

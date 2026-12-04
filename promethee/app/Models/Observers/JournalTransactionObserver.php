<?php

namespace App\Models\Observers;

use App\Models\Journal;
use App\Models\JournalTransaction;

/**
 * Class JournalTransactionObserver
 */
class JournalTransactionObserver
{
    /**
     * Set the ID to a UUID
     */
    public function creating(JournalTransaction $transaction): void
    {
        if (!$transaction->id) {
            $transaction->id = \Ramsey\Uuid\Uuid::uuid4()->toString();
        }
    }

    /**
     * Apply only the change in net value, not the entire amount on every save.
     */
    public function saved(JournalTransaction $transaction): void
    {
        $current = (int) $transaction->credit - (int) $transaction->debit;

        $originalJournal = $transaction->getRawOriginal('journal_id');

        $original = (int) $transaction->getRawOriginal('credit') - (int) $transaction->getRawOriginal('debit');

        if ($originalJournal !== null && (string) $originalJournal !== (string) $transaction->journal_id) {
            $this->adjustBalance($originalJournal, -$original);
            $this->adjustBalance($transaction->journal_id, $current);
        } else {
            $this->adjustBalance($transaction->journal_id, $current - $original);
        }
    }

    public function deleted(JournalTransaction $transaction): void
    {
        $this->adjustBalance($transaction->journal_id, (int) $transaction->debit - (int) $transaction->credit);
    }

    private function adjustBalance($journalId, int $delta): void
    {
        if ($delta !== 0) {
            // SQL arithmetic avoids overwriting a balance read by another writer.
            Journal::query()->whereKey($journalId)->increment('balance', $delta);
        }
    }
}

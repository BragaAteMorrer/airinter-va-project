<?php

namespace Tests;

use App\Models\Journal;
use App\Models\Setting;
use App\Repositories\JournalRepository;
use App\Support\Money;

final class PrometheeAccountingCurrencyTest extends TestCase
{
    public function test_admin_cannot_relabel_existing_accounting_entries(): void
    {
        // The isolated test database is installed; use a non-installer encryption key.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $admin = $this->createAdminUser();
        $setting = Setting::where('key', 'units.currency')->firstOrFail();
        $original = $setting->value;
        $other = $original === 'EUR' ? 'USD' : 'EUR';
        $journal = Journal::factory()->create(['currency' => $original]);
        $entry = app(JournalRepository::class)->post($journal, Money::createFromAmount(100));
        $before = $entry->fresh()->getAttributes();

        $this->actingAs($admin, 'web')->post('/admin/settings', [
            $setting->id => $other,
        ])->assertRedirect('/admin/settings')->assertSessionHasErrors('currency');

        $this->assertSame($original, $setting->fresh()->value);
        $this->assertSame($original, $journal->fresh()->currency);
        $this->assertEquals($before, $entry->fresh()->getAttributes());
    }
}

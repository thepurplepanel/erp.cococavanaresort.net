<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Services\AccountingLedger;
use App\Services\AccountingSetup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountingLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_post_and_reversal_preserve_balanced_immutable_entries(): void
    {
        $this->travelTo('2026-12-10 00:00:00');
        $branch = Branch::factory()->create(['currency' => 'PHP']);
        app(AccountingSetup::class)->activate($branch);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $cash = $this->account($branch, '100', 'asset');
        $income = $this->account($branch, '400', 'income');
        $ledger = app(AccountingLedger::class);
        $entry = $ledger->post($branch, '2026-12-10', 'Room charge', [
            ['account_id' => $cash, 'debit' => 10000, 'credit' => 0],
            ['account_id' => $income, 'debit' => 0, 'credit' => 10000],
        ], $user);
        $reversal = $ledger->reverse($branch, $entry, '2026-12-11', 'Correction', $user);

        $this->assertDatabaseHas('journal_entries', ['id' => $entry, 'number' => 1, 'currency' => 'PHP']);
        $this->assertDatabaseHas('journal_entries', ['id' => $reversal, 'number' => 2, 'reverses_entry_id' => $entry]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entry, 'accounting_account_id' => $cash, 'debit' => 10000, 'credit' => 0]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $reversal, 'accounting_account_id' => $cash, 'debit' => 0, 'credit' => 10000]);
    }

    public function test_unbalanced_or_foreign_account_entries_do_not_post(): void
    {
        $this->travelTo('2026-12-10 00:00:00');
        $branch = Branch::factory()->create();
        app(AccountingSetup::class)->activate($branch);
        $other = Branch::factory()->create();
        $cash = $this->account($branch, '100', 'asset');
        $foreign = $this->account($other, '400', 'income');
        $income = $this->account($branch, '400', 'income');
        $ledger = app(AccountingLedger::class);
        foreach ([
            [['account_id' => $cash, 'debit' => 100, 'credit' => 0], ['account_id' => $income, 'debit' => 0, 'credit' => 99]],
            [['account_id' => $cash, 'debit' => 100, 'credit' => 0], ['account_id' => $foreign, 'debit' => 0, 'credit' => 100]],
        ] as $lines) {
            try {
                $ledger->post($branch, '2026-12-10', 'Invalid', $lines, null);
                $this->fail('Invalid journal entry was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('lines', $exception->errors());
            }
        }

        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseHas('accounting_books', ['branch_id' => $branch->id, 'next_entry_number' => 1]);
    }

    public function test_duplicate_sources_and_closed_periods_are_rejected(): void
    {
        $this->travelTo('2026-12-10 00:00:00');
        $branch = Branch::factory()->create();
        app(AccountingSetup::class)->activate($branch);
        $cash = $this->account($branch, '100', 'asset');
        $income = $this->account($branch, '400', 'income');
        $lines = [['account_id' => $cash, 'debit' => 100, 'credit' => 0], ['account_id' => $income, 'debit' => 0, 'credit' => 100]];
        $ledger = app(AccountingLedger::class);
        $ledger->post($branch, '2026-12-10', 'First', $lines, null, 'payment', 1);
        DB::table('accounting_books')->where('branch_id', $branch->id)->update(['closed_through' => '2026-12-10']);
        foreach ([['2026-12-11', 'payment', 1, 'source'], ['2026-12-10', null, null, 'date']] as [$date, $source, $id, $error]) {
            try {
                $ledger->post($branch, $date, 'Invalid', $lines, null, $source, $id);
                $this->fail('Invalid journal entry was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($error, $exception->errors());
            }
        }

        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_actor_must_belong_to_branch(): void
    {
        $branch = Branch::factory()->create();
        $user = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        app(AccountingLedger::class)->post($branch, '2026-12-10', 'Entry', [], $user);
    }

    private function account(Branch $branch, string $code, string $type): int
    {
        return DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => $code, 'name' => $code, 'type' => $type, 'is_active' => true,
        ]);
    }
}

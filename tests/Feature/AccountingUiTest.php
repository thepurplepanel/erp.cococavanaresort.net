<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use App\Services\AccountingLedger;
use App\Services\AccountingOperations;
use App\Services\AccountingReports;
use App\Services\AccountingSetup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountingUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_custom_account_can_be_deleted_only_without_history_or_links(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $account = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => '501', 'name' => 'Unused custom expense', 'type' => 'expense',
        ]);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($manager)->test('pages::accounting')
            ->assertSee('Delete Unused custom expense')
            ->call('deleteAccount', $account)->assertHasNoErrors()
            ->assertSee('Unused account deleted.');

        $this->assertDatabaseMissing('accounting_accounts', ['id' => $account]);
        $this->assertDatabaseHas('accounting_events', ['branch_id' => $branch->id, 'event' => 'account_deleted', 'created_by' => $manager->id]);
        setPermissionsTeamId(null);
    }

    public function test_used_account_can_be_deactivated_and_restored_without_losing_ledger_history(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        app(AccountingSetup::class)->activate($branch);
        $expense = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => '501', 'name' => 'Custom expense', 'type' => 'expense',
        ]);
        $equity = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '3000')->value('id');
        $entry = app(AccountingLedger::class)->post($branch, '2026-12-10', 'Expense', [
            ['account_id' => $expense, 'debit' => 1000, 'credit' => 0],
            ['account_id' => $equity, 'debit' => 0, 'credit' => 1000],
        ], $manager);
        setPermissionsTeamId($branch->id);

        $page = Livewire::actingAs($manager)->test('pages::accounting')
            ->call('deleteAccount', $expense)->assertHasErrors(['account'])
            ->assertSee('This account has history or linked records')
            ->call('setAccountActive', $expense, false)->assertHasNoErrors()
            ->assertSee('Reactivate Custom expense');
        $this->assertDatabaseHas('accounting_accounts', ['id' => $expense, 'is_active' => false]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entry, 'accounting_account_id' => $expense, 'debit' => 1000]);
        $this->assertSame(1000, (int) app(AccountingReports::class)->balances($branch, '2026-12-10')->firstWhere('id', $expense)->debit);
        Livewire::actingAs($manager)->test('pages::accounting', ['section' => 'journal'])->assertDontSee('501 · Custom expense');
        app(AccountingLedger::class)->reverse($branch, $entry, '2026-12-10', 'Correction', $manager);
        $page->call('setAccountActive', $expense, true)->assertHasNoErrors();
        $this->assertDatabaseHas('accounting_accounts', ['id' => $expense, 'is_active' => true]);
        $this->assertDatabaseHas('accounting_events', ['branch_id' => $branch->id, 'event' => 'account_deactivated']);
        $this->assertDatabaseHas('accounting_events', ['branch_id' => $branch->id, 'event' => 'account_reactivated']);
        setPermissionsTeamId(null);
    }

    public function test_account_lifecycle_protects_system_accounts_permissions_branches_and_payment_mappings(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $other = Branch::factory()->create(['timezone' => 'UTC']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $viewer = $this->userWithPermissions($branch, ['accounting.view']);
        app(AccountingSetup::class)->activate($branch);
        $system = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '1100')->value('id');
        $custom = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => '101', 'name' => 'Mapped cash', 'type' => 'asset', 'financial_kind' => 'cash',
        ]);
        $foreign = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $other->id, 'code' => '102', 'name' => 'Other branch', 'type' => 'expense',
        ]);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['accounting_account_id' => $custom]);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($viewer)->test('pages::accounting')->call('deleteAccount', $custom)->assertForbidden();
        Livewire::actingAs($manager)->test('pages::accounting')
            ->call('deleteAccount', $system)->assertHasErrors(['account'])
            ->call('setAccountActive', $system, false)->assertHasErrors(['account'])
            ->call('deleteAccount', $foreign)->assertHasErrors(['account'])
            ->call('deleteAccount', $custom)->assertHasErrors(['account'])
            ->call('setAccountActive', $custom, false)->assertHasErrors(['account'])
            ->assertSee('Remap all linked payment methods');
        $this->assertDatabaseHas('accounting_accounts', ['id' => $system, 'is_active' => true]);
        $this->assertDatabaseHas('accounting_accounts', ['id' => $custom, 'is_active' => true]);
        $this->assertDatabaseHas('accounting_accounts', ['id' => $foreign, 'branch_id' => $other->id]);
        setPermissionsTeamId(null);
    }

    public function test_pending_journal_and_open_payroll_prevent_account_deactivation(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $reviewer = $this->userWithPermissions($branch, ['accounting.view', 'accounting.approve']);
        app(AccountingSetup::class)->activate($branch);
        $expense = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => '501', 'name' => 'Pending expense', 'type' => 'expense',
        ]);
        $liability = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $branch->id, 'code' => '201', 'name' => 'Payroll payable', 'type' => 'liability',
        ]);
        $equity = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '3000')->value('id');
        app(AccountingOperations::class)->requestGeneral($branch, $manager, '2026-12-10', 'Pending', [
            ['account_id' => $expense, 'debit' => 1000, 'credit' => 0],
            ['account_id' => $equity, 'debit' => 0, 'credit' => 1000],
        ]);
        $requestId = DB::table('accounting_requests')->where('branch_id', $branch->id)->value('id');
        DB::table('hr_payroll_periods')->insert([
            'branch_id' => $branch->id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-10',
            'status' => 'approved', 'created_by' => $manager->id, 'payroll_liability_account_id' => $liability,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($manager)->test('pages::accounting')
            ->call('deleteAccount', $expense)->assertHasErrors(['account'])
            ->call('setAccountActive', $expense, false)->assertHasErrors(['account'])
            ->assertSee('Review pending journal requests')
            ->call('setAccountActive', $liability, false)->assertHasErrors(['account'])
            ->assertSee('used by active payroll or employee advances');
        $this->assertDatabaseHas('accounting_accounts', ['id' => $expense, 'is_active' => true]);
        $this->assertDatabaseHas('accounting_accounts', ['id' => $liability, 'is_active' => true]);
        app(AccountingOperations::class)->review($branch, $reviewer, $requestId, false, 'Incorrect request');
        Livewire::actingAs($manager)->test('pages::accounting')
            ->call('deleteAccount', $expense)->assertHasErrors(['account'])
            ->call('setAccountActive', $expense, false)->assertHasNoErrors();
        $this->assertDatabaseHas('accounting_accounts', ['id' => $expense, 'is_active' => false]);
        setPermissionsTeamId(null);
    }

    public function test_accounting_pages_have_separate_content_navigation_and_authorization(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $viewer = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage', 'accounting.close']);
        $unauthorized = $this->userWithPermissions($branch, []);
        $pages = [
            'accounting' => 'Setup and financial accounts',
            'accounting.journal' => 'Recent journal entries',
            'accounting.approvals' => 'Journal review history',
            'accounting.reconciliation' => 'Cash count / reconciliation',
            'accounting.statements' => 'Trial balance and balance sheet are cumulative',
            'accounting.periods' => 'Period closing',
        ];

        foreach (array_keys($pages) as $route) {
            $this->actingAs($unauthorized)->get(route($route))->assertForbidden();
        }
        foreach (array_slice(array_keys($pages), 1) as $route) {
            $this->actingAs($viewer)->get(route($route))->assertOk()
                ->assertSeeText('Accounting is not active for this branch.')
                ->assertSee('href="'.route('accounting').'"', false);
        }

        app(AccountingSetup::class)->activate($branch);
        foreach ($pages as $route => $content) {
            $response = $this->actingAs($viewer)->get(route($route))->assertOk()->assertSeeText($content);
            $this->assertMatchesRegularExpression('/href="'.preg_quote(route($route), '/').'"\s+class="active"\s+aria-current="page"/', $response->getContent());
            foreach (array_diff($pages, [$content]) as $otherContent) {
                $response->assertDontSeeText($otherContent);
            }
        }
        setPermissionsTeamId(null);
    }

    public function test_account_creation_and_renaming_use_separate_branch_scoped_pages(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $other = Branch::factory()->create(['timezone' => 'UTC']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $viewer = $this->userWithPermissions($branch, ['accounting.view']);
        $foreignAccount = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $other->id, 'code' => '101', 'name' => 'Other branch', 'type' => 'asset',
        ]);

        $this->actingAs($manager)->get(route('accounting'))->assertOk()
            ->assertSee('href="'.route('accounting.accounts.create').'"', false)
            ->assertDontSee('wire:submit="createAccount"', false)
            ->assertDontSee('wire:submit="renameAccount"', false);
        $createPage = $this->actingAs($manager)->get(route('accounting.accounts.create'))->assertOk()
            ->assertSeeText('Add account')->assertDontSeeText('Setup and financial accounts');
        $this->assertSame(1, substr_count($createPage->getContent(), 'aria-current="page"'));
        $this->actingAs($viewer)->get(route('accounting.accounts.create'))->assertForbidden();
        $this->actingAs($manager)->get(route('accounting.accounts.edit', $foreignAccount))->assertNotFound();

        setPermissionsTeamId($branch->id);
        Livewire::actingAs($manager)->test('pages::accounting.form')
            ->set('code', '100')->set('name', 'Cash drawer')->set('type', 'asset')->set('financialKind', 'cash')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('accounting'));
        $accountId = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $this->assertNotNull($accountId);
        $this->actingAs($manager)->get(route('accounting'))->assertOk()
            ->assertSee('href="'.route('accounting.accounts.edit', $accountId).'"', false);
        $this->actingAs($viewer)->get(route('accounting'))->assertOk()
            ->assertDontSee('href="'.route('accounting.accounts.create').'"', false)
            ->assertDontSee('href="'.route('accounting.accounts.edit', $accountId).'"', false);
        $this->actingAs($viewer)->get(route('accounting.accounts.edit', $accountId))->assertForbidden();
        $this->actingAs($manager)->get(route('accounting.accounts.edit', $accountId))->assertOk()
            ->assertSeeText('Edit account');
        Livewire::actingAs($manager)->test('pages::accounting.form', ['account' => $accountId])
            ->assertSet('name', 'Cash drawer')
            ->set('name', 'Cash register')->call('save')->assertHasNoErrors()->assertRedirect(route('accounting'));
        $this->assertDatabaseHas('accounting_accounts', [
            'id' => $accountId, 'branch_id' => $branch->id, 'code' => '100', 'name' => 'Cash register',
            'type' => 'asset', 'financial_kind' => 'cash',
        ]);
        setPermissionsTeamId(null);
    }

    public function test_account_form_preserves_service_validation_and_checks_permissions_on_updates(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        setPermissionsTeamId($branch->id);
        $form = Livewire::actingAs($manager)->test('pages::accounting.form')
            ->set('code', '100')->set('name', 'Cash')->set('type', 'expense')->set('financialKind', 'cash')
            ->call('save')->assertHasErrors(['financialKind']);
        $this->assertDatabaseMissing('accounting_accounts', ['branch_id' => $branch->id, 'code' => '100']);
        $manager->revokePermissionTo('accounting.manage');
        $form->set('type', 'asset')->assertForbidden();
        $this->assertDatabaseMissing('accounting_accounts', ['branch_id' => $branch->id, 'code' => '100']);
        setPermissionsTeamId(null);
    }

    public function test_account_form_livewire_request_retains_branch_permissions(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $page = $this->actingAs($manager)->get(route('accounting.accounts.create'))->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            ->first(fn (string $value): bool => (json_decode($value, true)['memo']['name'] ?? null) === 'pages::accounting.form');
        $this->assertNotNull($snapshot);
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => ['code' => '200', 'name' => 'Main bank', 'type' => 'asset', 'financialKind' => 'bank'],
            'calls' => [['path' => '', 'method' => 'save', 'params' => []]],
        ]]];

        $this->actingAs($manager->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertOk();
        $this->assertDatabaseHas('accounting_accounts', ['branch_id' => $branch->id, 'code' => '200', 'name' => 'Main bank']);
        setPermissionsTeamId($branch->id);
        $manager->revokePermissionTo('accounting.manage');
        setPermissionsTeamId(null);
        $this->actingAs($manager->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertForbidden();
    }

    public function test_setup_posting_approval_and_reports_through_the_accounting_page(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $user = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage', 'accounting.approve', 'accounting.close', 'billing.manage']);
        $reviewer = $this->userWithPermissions($branch, ['accounting.view', 'accounting.approve']);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($user)->test('pages::accounting.form')
            ->set('code', '100')->set('name', 'Cash drawer')->set('type', 'asset')->set('financialKind', 'cash')
            ->call('save')->assertHasNoErrors();
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $page = Livewire::actingAs($user)->test('pages::accounting');
        $page->set('methodId', (string) $method->id)->set('mappingAccountId', (string) $cash)->call('mapMethod')->assertHasNoErrors()
            ->call('activate')->assertHasNoErrors();
        Livewire::actingAs($user)->test('pages::accounting.form')
            ->set('code', '500')->set('name', 'Supplies')->set('type', 'expense')
            ->call('save')->assertHasNoErrors();
        $expense = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '500')->value('id');
        $equity = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '3000')->value('id');
        $journal = Livewire::actingAs($user)->test('pages::accounting', ['section' => 'journal']);
        $journal->set('entryType', 'general')
            ->set('journalLines.0.account_id', (string) $cash)->set('journalLines.0.debit', '100.00')
            ->set('journalLines.1.account_id', (string) $equity)->set('journalLines.1.credit', '100.00')
            ->set('description', 'Opening cash')->call('saveEntry')->assertHasNoErrors();
        $requestId = DB::table('accounting_requests')->value('id');
        Livewire::actingAs($user)->test('pages::accounting', ['section' => 'approvals'])->call('review', $requestId, true)->assertHasErrors(['request']);
        Livewire::actingAs($reviewer)->test('pages::accounting', ['section' => 'approvals'])->call('review', $requestId, true)->assertHasNoErrors();
        Livewire::actingAs($user)->test('pages::accounting', ['section' => 'journal'])
            ->set('entryType', 'expense')->set('firstAccount', (string) $cash)->set('secondAccount', (string) $expense)
            ->set('description', 'Supplies')->set('amount', '25.00')->call('saveEntry')->assertHasNoErrors();
        Livewire::actingAs($user)->test('pages::accounting', ['section' => 'reconciliation'])
            ->set('reconcileAccount', (string) $cash)->set('actualBalance', '74.00')->set('explanation', 'One peso missing')
            ->call('reconcile')->assertHasNoErrors();

        $this->assertDatabaseHas('accounting_requests', ['id' => $requestId, 'status' => 'approved', 'reviewed_by' => $reviewer->id]);
        $this->assertDatabaseHas('accounting_reconciliations', ['branch_id' => $branch->id, 'book_balance' => 7500, 'actual_balance' => 7400]);
        $this->actingAs($user)->get(route('billing.payment-methods'))->assertOk()->assertSeeText('Shared account: Cash drawer')->assertSeeText('75.00 as of today');
        $billingOnly = $this->userWithPermissions($branch, ['billing.manage']);
        $this->actingAs($billingOnly)->get(route('billing.payment-methods'))->assertOk()->assertDontSee('Shared account:');
        $params = ['type' => 'balance', 'from' => '2026-12-01', 'to' => '2026-12-10'];
        $this->actingAs($user)->get(route('accounting.print', $params))->assertOk()->assertSeeText('Assets: 75.00; liabilities and equity: 75.00');
        $this->actingAs($user)->get(route('accounting.export', $params))->assertOk()->assertDownload();
        setPermissionsTeamId(null);
    }

    public function test_permissions_and_branch_isolation_protect_accounting_and_exports(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $other = Branch::factory()->create(['timezone' => 'UTC']);
        app(AccountingSetup::class)->activate($branch);
        app(AccountingSetup::class)->activate($other);
        $viewer = $this->userWithPermissions($branch, ['accounting.view']);
        $unauthorized = $this->userWithPermissions($branch, []);
        $manager = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $method = $branch->paymentMethods()->create(['name' => 'New method', 'type' => 'cash', 'is_active' => true]);
        $foreignAccount = DB::table('accounting_accounts')->insertGetId([
            'branch_id' => $other->id, 'code' => '100', 'name' => 'Other branch cash', 'type' => 'asset', 'financial_kind' => 'cash',
        ]);
        DB::table('accounting_accounts')->insert([
            'branch_id' => $branch->id, 'code' => '501', 'name' => '=SUM(1,2)', 'type' => 'expense',
        ]);
        $params = ['type' => 'trial', 'from' => '2026-12-01', 'to' => '2026-12-10'];

        $this->actingAs($unauthorized)->get(route('accounting'))->assertForbidden();
        $this->actingAs($unauthorized)->get(route('accounting.export', $params))->assertForbidden();
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($viewer)->test('pages::accounting')->call('activate')->assertForbidden();
        Livewire::actingAs($manager)->test('pages::accounting')->set('methodId', (string) $method->id)
            ->set('mappingAccountId', (string) $foreignAccount)->call('mapMethod')->assertHasErrors(['mapping']);
        $this->assertDatabaseHas('payment_methods', ['id' => $method->id, 'accounting_account_id' => null]);
        $this->actingAs($viewer)->get(route('accounting.print', $params))->assertOk()->assertSeeText('Trial balance')->assertDontSee('Other branch cash');
        $csv = $this->actingAs($viewer)->get(route('accounting.export', $params))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=SUM(1,2)", $csv);
        $this->assertStringNotContainsString('Other branch cash', $csv);
        setPermissionsTeamId(null);
    }

    public function test_livewire_updates_retain_branch_permissions(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $user = $this->userWithPermissions($branch, ['accounting.view']);
        app(AccountingSetup::class)->activate($branch);
        $page = $this->actingAs($user)->get(route('accounting.statements'))->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            ->first(fn (string $value): bool => (json_decode($value, true)['memo']['name'] ?? null) === 'pages::accounting');
        $this->assertNotNull($snapshot);
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => ['reportType' => 'income'],
            'calls' => [['path' => '', 'method' => 'applyReport', 'params' => []]],
        ]]];

        $updated = $this->actingAs($user->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertOk();
        $this->assertStringContainsString('Financial statements', $updated->json('components.0.effects.html'));
        $this->assertStringNotContainsString('Setup and financial accounts', $updated->json('components.0.effects.html'));
        setPermissionsTeamId($branch->id);
        $user->revokePermissionTo('accounting.view');
        setPermissionsTeamId(null);
        $this->actingAs($user->fresh())->withHeader('X-Livewire', 'true')
            ->postJson(app('livewire')->getUpdateUri(), $payload)->assertForbidden();
    }

    public function test_permission_migration_grants_existing_branch_administrators_accounting_permissions(): void
    {
        $branch = Branch::factory()->create();
        setPermissionsTeamId($branch->id);
        $role = Role::create(['name' => 'Administrator', 'guard_name' => 'web', 'branch_id' => $branch->id]);
        $migration = require database_path('migrations\\2026_12_11_040705_grant_accounting_permissions_to_administrators.php');

        $migration->up();

        $this->assertTrue($role->fresh()->hasAllPermissions(['accounting.view', 'accounting.manage', 'accounting.approve', 'accounting.close']));
        setPermissionsTeamId(null);
    }

    public function test_closing_period_blocks_posting_and_pending_requests_must_be_reviewed(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $actor = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage', 'accounting.close']);
        $reviewer = $this->userWithPermissions($branch, ['accounting.view', 'accounting.approve']);
        app(AccountingSetup::class)->activate($branch);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $actor, '100', 'Cash', 'asset', 'cash');
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $equity = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '3000')->value('id');
        $ops->requestGeneral($branch, $actor, '2026-12-10', 'Opening', [
            ['account_id' => $cash, 'debit' => 1000, 'credit' => 0], ['account_id' => $equity, 'debit' => 0, 'credit' => 1000],
        ]);
        try {
            $ops->closePeriod($branch, $actor, '2026-12-10');
            $this->fail('A pending request was ignored.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('date', $exception->errors());
        }
        $ops->review($branch, $reviewer, DB::table('accounting_requests')->value('id'), true, null);
        $ops->closePeriod($branch, $actor, '2026-12-10');

        $this->expectException(ValidationException::class);
        $ops->requestGeneral($branch, $actor, '2026-12-10', 'Late', [
            ['account_id' => $cash, 'debit' => 1000, 'credit' => 0], ['account_id' => $equity, 'debit' => 0, 'credit' => 1000],
        ]);
    }

    public function test_ledger_shows_opening_and_running_balances_and_currency_cannot_be_changed(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $actor = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage', 'branches.manage']);
        $reviewer = $this->userWithPermissions($branch, ['accounting.view', 'accounting.approve']);
        app(AccountingSetup::class)->activate($branch);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $actor, '100', 'Cash', 'asset', 'cash');
        $ops->createAccount($branch, $actor, '500', 'Supplies', 'expense', null);
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $expense = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '500')->value('id');
        $equity = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '3000')->value('id');
        $ops->requestGeneral($branch, $actor, '2026-12-10', 'Opening', [
            ['account_id' => $cash, 'debit' => 10000, 'credit' => 0], ['account_id' => $equity, 'debit' => 0, 'credit' => 10000],
        ]);
        $ops->review($branch, $reviewer, DB::table('accounting_requests')->value('id'), true, null);
        $ops->postSimple($branch, $actor, 'expense', '2026-12-11', 'Supplies', $cash, $expense, 2500);
        $report = app(AccountingReports::class)->report($branch, ['type' => 'ledger', 'from' => '2026-12-11', 'to' => '2026-12-11']);

        $this->assertContains(['2026-12-11', '', '100', 'Cash', 'Opening balance', '', '', '', '', '100.00'], $report['rows']);
        $this->assertContains(['2026-12-11', '2', '100', 'Cash', 'Supplies', 'Manual', $actor->name, '0.00', '25.00', '75.00'], $report['rows']);
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($actor)->test('pages::branches.form', ['branch' => $branch])
            ->set('currency', 'USD')->call('save')->assertHasErrors(['currency']);
        $this->assertSame('PHP', $branch->fresh()->currency);
        setPermissionsTeamId(null);
    }

    public function test_financial_statements_show_totals_and_warn_when_books_do_not_balance(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $actor = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        app(AccountingSetup::class)->activate($branch);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $actor, '100', 'Cash drawer', 'asset', 'cash');
        $ops->createAccount($branch, $actor, '050', 'Early expense', 'expense', null);
        $ops->createAccount($branch, $actor, '051', 'Early liability', 'liability', null);
        $ops->createAccount($branch, $actor, '9000', 'Late asset', 'asset', null);
        $accounts = DB::table('accounting_accounts')->where('branch_id', $branch->id)->pluck('id', 'code');
        $ledger = app(AccountingLedger::class);
        $entry = $ledger->post($branch, '2026-12-10', 'Opening', [
            ['account_id' => $accounts['100'], 'debit' => 10000, 'credit' => 0],
            ['account_id' => $accounts['3000'], 'debit' => 0, 'credit' => 10000],
        ], $actor);
        $ops->postSimple($branch, $actor, 'expense', '2026-12-10', 'Utilities', $accounts['100'], $accounts['5100'], 2000);
        $ops->postSimple($branch, $actor, 'income', '2026-12-10', 'Other income', $accounts['100'], $accounts['4900'], 4000);
        $ledger->post($branch, '2026-12-10', 'Payable', [
            ['account_id' => $accounts['100'], 'debit' => 1000, 'credit' => 0],
            ['account_id' => $accounts['2100'], 'debit' => 0, 'credit' => 1000],
        ], $actor);
        $filters = ['type' => 'balance', 'from' => '2026-12-01', 'to' => '2026-12-10'];

        $this->actingAs($actor)->get(route('accounting.print', $filters))->assertOk()
            ->assertSeeText('Assets: 130.00; liabilities and equity: 130.00')
            ->assertSeeText('Liabilities: 10.00; equity including accumulated income / loss: 120.00')
            ->assertSeeText('Balanced')
            ->assertSeeTextInOrder(['Late asset', 'Early liability']);
        $csv = $this->actingAs($actor)->get(route('accounting.export', $filters))->assertOk()->streamedContent();
        $this->assertStringContainsString('Balanced', $csv);
        $balance = app(AccountingReports::class)->report($branch, $filters);
        $this->assertContains('Balanced: assets equal liabilities and equity.', $balance['notes']);
        $trial = app(AccountingReports::class)->report($branch, array_merge($filters, ['type' => 'trial']));
        $this->assertContains('Total debit: 150.00; total credit: 150.00', $trial['notes']);
        $this->assertContains('Balanced: debits equal credits.', $trial['notes']);
        $income = app(AccountingReports::class)->report($branch, array_merge($filters, ['type' => 'income']));
        $this->assertContains('Total income: 40.00; total expenses: 20.00', $income['notes']);
        $this->assertContains('Net income: 20.00', $income['notes']);
        $this->actingAs($actor)->get(route('accounting.print', array_merge($filters, ['type' => 'income'])))->assertOk()
            ->assertSeeTextInOrder(['Other income', 'Early expense']);

        DB::table('journal_lines')->where('journal_entry_id', $entry)->where('accounting_account_id', $accounts['100'])->update(['debit' => 10001]);
        $this->actingAs($actor)->get(route('accounting.print', $filters))->assertOk()
            ->assertSeeText('Out of balance: assets exceed liabilities and equity by 0.01');
        $trial = app(AccountingReports::class)->report($branch, array_merge($filters, ['type' => 'trial']));
        $this->assertContains('Out of balance: debits exceed credits by 0.01', $trial['notes']);
        DB::table('journal_lines')->where('journal_entry_id', $entry)->where('accounting_account_id', $accounts['100'])->update(['debit' => 9999]);
        $balance = app(AccountingReports::class)->report($branch, $filters);
        $this->assertContains('Out of balance: liabilities and equity exceed assets by 0.01', $balance['notes']);
        $trial = app(AccountingReports::class)->report($branch, array_merge($filters, ['type' => 'trial']));
        $this->assertContains('Out of balance: credits exceed debits by 0.01', $trial['notes']);
    }

    public function test_journal_account_choices_follow_entry_kind_and_clear_previous_selections(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $actor = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        app(AccountingSetup::class)->activate($branch);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $actor, '100', 'Cash drawer', 'asset', 'cash');
        $ops->createAccount($branch, $actor, '101', 'Equipment', 'asset', null);
        $ops->createAccount($branch, $actor, '102', 'Bank account', 'asset', 'bank');
        DB::table('accounting_accounts')->insert([
            'branch_id' => $branch->id, 'code' => '599', 'name' => 'Inactive expense', 'type' => 'expense', 'is_active' => false,
        ]);
        $other = Branch::factory()->create();
        DB::table('accounting_accounts')->insert([
            'branch_id' => $other->id, 'code' => '598', 'name' => 'Other branch expense', 'type' => 'expense', 'is_active' => true,
        ]);
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $expense = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '5100')->value('id');
        setPermissionsTeamId($branch->id);

        $page = Livewire::actingAs($actor)->test('pages::accounting', ['section' => 'journal'])
            ->assertSee('Cash drawer')->assertSee('Utilities')->assertDontSee('Other income')->assertDontSee('Equipment')
            ->assertDontSee('Inactive expense')->assertDontSee('Other branch expense')->assertSee('Expense account');
        preg_match('/<select[^>]*wire:model="firstAccount"[^>]*>.*?<\/select>/s', $page->html(), $firstSelect);
        $this->assertStringContainsString('Cash drawer', $firstSelect[0]);
        $this->assertStringNotContainsString('Utilities', $firstSelect[0]);
        preg_match('/<select[^>]*wire:model="secondAccount"[^>]*>.*?<\/select>/s', $page->html(), $secondSelect);
        $this->assertStringContainsString('Utilities', $secondSelect[0]);
        $this->assertStringNotContainsString('Cash drawer', $secondSelect[0]);
        $page->set('firstAccount', (string) $cash)->set('secondAccount', (string) $expense)
            ->set('entryType', 'income')->assertSet('firstAccount', '')->assertSet('secondAccount', '')
            ->assertSee('Cash drawer')->assertSee('Other income')->assertDontSee('Utilities')->assertDontSee('Equipment')
            ->set('entryType', 'transfer')->assertSee('Cash drawer')->assertSee('Bank account')
            ->assertDontSee('Other income')->assertDontSee('Utilities')->assertDontSee('Equipment')
            ->set('entryType', 'general')->assertSee('Equipment')->assertSee('Utilities')->assertSee('Other income')
            ->assertSee('label="Asset"', false)->assertSee('label="Liability"', false);
        $page->set('entryType', 'expense')->set('firstAccount', (string) $cash)->set('secondAccount', (string) $cash)
            ->set('amount', '10.00')->set('description', 'Invalid accounts')->call('saveEntry')->assertHasErrors(['accounts']);
        $this->assertDatabaseCount('journal_entries', 0);
        Livewire::actingAs($actor)->test('pages::accounting.form')
            ->assertDontSee('Financial kind')
            ->set('type', 'asset')->assertSee('Financial kind')->set('financialKind', 'bank')
            ->set('type', 'expense')->assertDontSee('Financial kind')->assertSet('financialKind', '');
        setPermissionsTeamId(null);
    }

    public function test_general_journal_requires_balanced_multi_account_lines_before_review(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $actor = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        $reviewer = $this->userWithPermissions($branch, ['accounting.view', 'accounting.approve']);
        app(AccountingSetup::class)->activate($branch);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $actor, '100', 'Cash', 'asset', 'cash');
        $ops->createAccount($branch, $actor, '101', 'Bank', 'asset', 'bank');
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $bank = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '101')->value('id');
        $equity = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '3000')->value('id');
        setPermissionsTeamId($branch->id);
        $page = Livewire::actingAs($actor)->test('pages::accounting')->set('entryType', 'general')->call('addJournalLine')
            ->set('description', 'Opening balances')->set('journalLines.0.account_id', (string) $cash)->set('journalLines.0.debit', '10.00')
            ->set('journalLines.1.account_id', (string) $bank)->set('journalLines.1.debit', '20.00')
            ->set('journalLines.2.account_id', (string) $equity)->set('journalLines.2.credit', '29.00')
            ->call('saveEntry')->assertHasErrors(['lines']);
        $this->assertDatabaseCount('accounting_requests', 0);
        $page->set('journalLines.2.credit', '30.00')->call('saveEntry')->assertHasNoErrors();
        Livewire::actingAs($reviewer)->test('pages::accounting')->call('review', DB::table('accounting_requests')->value('id'), true)->assertHasNoErrors();
        $this->assertDatabaseCount('journal_lines', 3);
        setPermissionsTeamId(null);
    }

    public function test_ledger_pages_results_and_csv_includes_all_entries(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $actor = $this->userWithPermissions($branch, ['accounting.view', 'accounting.manage']);
        app(AccountingSetup::class)->activate($branch);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $actor, '100', 'Cash', 'asset', 'cash');
        $ops->createAccount($branch, $actor, '500', 'Supplies', 'expense', null);
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $expense = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '500')->value('id');
        for ($number = 1; $number <= 51; $number++) {
            $ops->postSimple($branch, $actor, 'expense', '2026-12-10', "Entry {$number}", $cash, $expense, 100);
        }
        $filters = ['type' => 'ledger', 'from' => '2026-12-10', 'to' => '2026-12-10'];
        $reports = app(AccountingReports::class);
        $this->assertCount(100, $reports->report($branch, $filters, 1)['rows']);
        $this->assertCount(4, $reports->report($branch, $filters, 2)['rows']);
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($actor)->test('pages::accounting', ['section' => 'statements'])->set('reportType', 'ledger')->call('applyReport')
            ->call('nextLedgerPage')->assertSet('ledgerPage', 2)->assertSee('Page 2');
        $this->actingAs($actor)->get(route('accounting.print', $filters + ['page' => 2]))->assertOk()->assertSeeText('Ledger page 2');
        $csv = $this->actingAs($actor)->get(route('accounting.export', $filters))->assertOk()->streamedContent();
        $this->assertStringContainsString('Entry 1', $csv);
        $this->assertStringContainsString('Entry 51', $csv);
        setPermissionsTeamId(null);
    }

    private function userWithPermissions(Branch $branch, array $permissions): User
    {
        app(PermissionSeeder::class)->run();
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        setPermissionsTeamId($branch->id);
        $user->givePermissionTo(Permission::query()->where('guard_name', 'web')->whereIn('name', $permissions)->get());
        setPermissionsTeamId(null);

        return $user;
    }
}

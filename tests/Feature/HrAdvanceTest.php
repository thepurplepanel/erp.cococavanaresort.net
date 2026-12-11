<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\AccountingOperations;
use App\Services\AccountingSetup;
use App\Services\HrAdvances;
use App\Services\HrPayroll;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HrAdvanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_advance_review_and_payroll_repayment_reconcile_to_receivable(): void
    {
        $this->travelTo('2026-12-11 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $preparer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.advances.view', 'hr.advances.manage', 'hr.advances.approve', 'hr.payroll.view', 'hr.payroll.manage']);
        $reviewer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.advances.view', 'hr.advances.approve', 'hr.payroll.view', 'hr.payroll.approve']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $preparer, '100', 'Cash', 'asset', 'cash');
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $ops->mapPaymentMethod($branch, $preparer, $method->id, $cash);
        app(AccountingSetup::class)->activate($branch);
        $ops->createAccount($branch, $preparer, '101', 'Employee advances', 'asset', null);
        $ops->createAccount($branch, $preparer, '600', 'Wages', 'expense', null);
        $ops->createAccount($branch, $preparer, '601', 'Net pay payable', 'liability', null);
        $ops->createAccount($branch, $preparer, '602', 'Deductions payable', 'liability', null);
        $accounts = DB::table('accounting_accounts')->where('branch_id', $branch->id)->pluck('id', 'code');
        $advances = app(HrAdvances::class);
        setPermissionsTeamId($branch->id);
        $advances->request($branch, $preparer, $employee->id, 20000);
        $id = DB::table('hr_employee_advances')->value('id');
        try {
            $advances->review($branch, $preparer, $id, true, '2026-12-11', $accounts['101'], $method->id, '');
            $this->fail('Requester was allowed to approve an advance.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('journal_entries', 0);
        }
        $advances->review($branch, $reviewer, $id, true, '2026-12-11', $accounts['101'], $method->id, '');
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $accounts['101'], 'debit' => 20000, 'credit' => 0]);
        $this->actingAs($reviewer)->get(route('hr.advances'))->assertOk()->assertSeeText('Outstanding 200.00');
        $payroll = app(HrPayroll::class);
        $period = $payroll->createPeriod($branch, $preparer, '2026-12-01', '2026-12-10');
        $amounts = array_fill_keys(HrPayroll::AMOUNTS, 0);
        $amounts['basic'] = 100000;
        $amounts['advance_repayment'] = 25000;
        try {
            $payroll->saveLine($branch, $preparer, $period, $employee->id, $amounts, $id);
            $this->fail('Repayment exceeded the advance balance.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_lines', 0);
        }
        $amounts['advance_repayment'] = 5000;
        $payroll->saveLine($branch, $preparer, $period, $employee->id, $amounts, $id);
        $payroll->submit($branch, $preparer, $period);
        $payroll->approve($branch, $reviewer, $period, '2026-12-11', $accounts['600'], $accounts['601'], $accounts['602'], true);
        $this->assertSame(15000, $advances->balance($branch, $id));
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $accounts['101'], 'debit' => 0, 'credit' => 5000]);
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $accounts['601'], 'debit' => 0, 'credit' => 95000]);
        Livewire::actingAs($reviewer)->test('pages::hr.advances')
            ->set('voidAdvanceId', (string) $id)->set('voidDate', '2026-12-11')->set('voidReason', 'Correction')->set('voidConfirmed', true)
            ->call('voidIssued')->assertHasErrors(['advance']);
        $payroll->voidPosted($branch, $reviewer, $period, '2026-12-11', 'Incorrect payroll', true);
        $this->assertSame(20000, $advances->balance($branch, $id));
        Livewire::actingAs($reviewer)->test('pages::hr.advances')
            ->set('voidAdvanceId', (string) $id)->set('voidDate', '2026-12-11')->set('voidReason', 'Advance returned')
            ->call('voidIssued')->assertHasErrors(['voidConfirmed'])
            ->set('voidConfirmed', true)->call('voidIssued')->assertHasNoErrors()->assertSee('Advance returned');
        $this->assertDatabaseHas('hr_employee_advances', ['id' => $id, 'status' => 'voided', 'void_reason' => 'Advance returned']);
        $this->assertSame(2, DB::table('journal_entries')->whereNotNull('reverses_entry_id')->count());
        try {
            $advances->voidIssued($branch, $reviewer, $id, '2026-12-11', 'Again', true);
            $this->fail('A voided advance was reversed twice.');
        } catch (ValidationException) {
            $this->assertSame(2, DB::table('journal_entries')->whereNotNull('reverses_entry_id')->count());
        }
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

<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\AccountingOperations;
use App\Services\AccountingSetup;
use App\Services\HrPayroll;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HrPayrollTest extends TestCase
{
    use RefreshDatabase;

    public function test_payroll_is_scoped_to_branch_and_requires_payroll_permissions(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $viewer = $this->userWithPermissions($branch, ['hr.payroll.view']);
        $outsider = $this->userWithPermissions($branch, []);
        $foreign = $this->userWithPermissions($other, ['hr.payroll.view', 'hr.payroll.manage']);
        setPermissionsTeamId($other->id);
        $id = app(HrPayroll::class)->createPeriod($other, $foreign, '2026-12-01', '2026-12-15');

        $this->actingAs($outsider)->get(route('hr.payroll'))->assertForbidden();
        $this->actingAs($viewer)->get(route('hr.payroll'))->assertOk()->assertDontSeeText('2026-12-01');
        $this->actingAs($viewer)->get(route('hr.payroll.period', $id))->assertNotFound();
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($viewer)->test('pages::hr.payroll.index')->set('start', '2026-12-01')->set('end', '2026-12-15')->call('createPeriod')->assertForbidden();
        setPermissionsTeamId(null);
    }

    public function test_reviewed_payroll_posts_balanced_aggregate_journals_and_cannot_post_twice(): void
    {
        $this->travelTo('2026-12-11 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC', 'currency' => 'PHP']);
        $preparer = $this->userWithPermissions($branch, ['hr.payroll.view', 'hr.payroll.manage', 'hr.payroll.approve']);
        $approver = $this->userWithPermissions($branch, ['hr.payroll.view', 'hr.payroll.approve', 'hr.payroll.pay', 'hr.payroll.remit', 'hr.reports.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $method = $branch->paymentMethods()->create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
        $ops = app(AccountingOperations::class);
        $ops->createAccount($branch, $preparer, '100', 'Cash', 'asset', 'cash');
        $cash = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '100')->value('id');
        $ops->mapPaymentMethod($branch, $preparer, $method->id, $cash);
        app(AccountingSetup::class)->activate($branch);
        $ops->createAccount($branch, $preparer, '600', 'Wages', 'expense', null);
        $ops->createAccount($branch, $preparer, '601', 'Net pay payable', 'liability', null);
        $ops->createAccount($branch, $preparer, '602', 'Deductions payable', 'liability', null);
        $ops->createAccount($branch, $preparer, '603', 'Service charges payable', 'liability', null);
        $expense = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '600')->value('id');
        $payable = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '601')->value('id');
        $deductions = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '602')->value('id');
        $serviceCharge = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', '603')->value('id');
        $payroll = app(HrPayroll::class);
        setPermissionsTeamId($branch->id);
        $period = $payroll->createPeriod($branch, $preparer, '2026-12-01', '2026-12-10');
        $this->actingAs($preparer)->get(route('hr.payroll.period', $period))->assertOk()->assertSeeText('Employee earnings and deductions');
        $amounts = array_fill_keys(HrPayroll::AMOUNTS, 0);
        $amounts['basic'] = 100000;
        $amounts['sss'] = 5000;
        $amounts['employer_sss'] = 7000;
        $amounts['service_charge'] = 20000;
        $payroll->saveLine($branch, $preparer, $period, $employee->id, $amounts);
        $lineId = DB::table('hr_payroll_lines')->where('period_id', $period)->value('id');
        $this->actingAs($preparer)->get(route('hr.payroll.payslip', [$period, $lineId]))->assertNotFound();
        $payroll->submit($branch, $preparer, $period);
        try {
            $payroll->approve($branch, $preparer, $period, '2026-12-11', $expense, $payable, $deductions, true);
            $this->fail('Preparer was allowed to approve their own payroll.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('journal_entries', 0);
        }
        Livewire::actingAs($approver)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('postingDate', '2026-12-11')->set('expenseId', (string) $expense)->set('payableId', (string) $payable)
            ->set('deductionId', (string) $deductions)->set('reviewed', true)
            ->call('approve')->assertHasErrors(['serviceChargeId'])
            ->set('serviceChargeId', (string) $payable)->call('approve')->assertHasErrors(['serviceChargeId'])
            ->set('serviceChargeId', (string) $serviceCharge)->call('approve')->assertHasNoErrors();
        $this->actingAs($approver)->get(route('hr.payroll.payslip', [$period, $lineId]))->assertOk()->assertSeeText('Service charge share')->assertSeeText('1150.00');
        $this->actingAs($approver)->get(route('hr.reports.print', ['type' => 'payroll', 'from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertOk()->assertSeeText('Service charge share')->assertSeeText('1200.00')->assertSeeText('200.00')->assertSeeText('1150.00');
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $expense, 'debit' => 107000, 'credit' => 0]);
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $payable, 'debit' => 0, 'credit' => 115000]);
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $serviceCharge, 'debit' => 20000, 'credit' => 0]);
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $deductions, 'debit' => 0, 'credit' => 12000]);
        $payroll->pay($branch, $approver, $period, '2026-12-11', $method->id);
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $cash, 'debit' => 0, 'credit' => 115000]);
        $this->assertDatabaseHas('hr_payroll_periods', ['id' => $period, 'status' => 'paid']);
        try {
            $payroll->pay($branch, $approver, $period, '2026-12-11', $method->id);
            $this->fail('Payroll payment was duplicated.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('journal_entries', 2);
        }
        $key = (string) Str::uuid();
        $payroll->remit($branch, $approver, $period, 'sss', 6000, '2026-12-11', $method->id, $key);
        $reportFilters = ['type' => 'remittances', 'from' => '2026-12-01', 'to' => '2026-12-31'];
        $this->actingAs($approver)->get(route('hr.reports.print', $reportFilters))->assertOk()->assertSeeText('60.00');
        $this->assertSame(['due' => 12000, 'paid' => 6000, 'remaining' => 6000], $payroll->remittanceBalances($branch, $period)['sss']);
        $this->assertDatabaseHas('journal_lines', ['accounting_account_id' => $deductions, 'debit' => 6000, 'credit' => 0]);
        try {
            $payroll->remit($branch, $approver, $period, 'sss', 6000, '2026-12-11', $method->id, $key);
            $this->fail('A repeated remittance was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_remittances', 1);
        }
        try {
            $payroll->remit($branch, $approver, $period, 'sss', 6001, '2026-12-11', $method->id, (string) Str::uuid());
            $this->fail('An excessive remittance was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_remittances', 1);
        }
        $payroll->remit($branch, $approver, $period, 'sss', 1000, '2026-12-12', $method->id, (string) Str::uuid());
        Livewire::actingAs($preparer)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('voidDate', '2026-12-11')->set('voidReason', 'Correction')->set('voidConfirmed', true)
            ->call('voidPosted')->assertForbidden();
        Livewire::actingAs($approver)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('voidDate', '2026-12-11')->set('voidReason', 'Correction')->set('voidConfirmed', true)
            ->call('voidPosted')->assertHasErrors(['date']);
        $this->assertDatabaseCount('journal_entries', 4);
        $this->assertSame(0, DB::table('journal_entries')->whereNotNull('reverses_entry_id')->count());
        $ops->closePeriod($branch, $approver, '2026-12-11');
        Livewire::actingAs($approver)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('voidDate', '2026-12-11')->set('voidReason', 'Correction')->set('voidConfirmed', true)
            ->call('voidPosted')->assertHasErrors(['date']);
        $this->assertDatabaseCount('journal_entries', 4);
        $this->assertDatabaseHas('hr_payroll_periods', ['id' => $period, 'status' => 'paid']);
        Livewire::actingAs($approver)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('voidDate', '2026-12-12')->set('voidReason', 'Correction')
            ->call('voidPosted')->assertHasErrors(['voidConfirmed'])
            ->set('voidConfirmed', true)->call('voidPosted')->assertHasNoErrors()->assertSee('Voided on');
        $this->assertDatabaseHas('hr_payroll_periods', ['id' => $period, 'status' => 'voided']);
        $this->actingAs($approver)->get(route('hr.reports.print', $reportFilters))->assertOk()->assertDontSeeText('60.00')->assertSeeText('No matching records.');
        $this->assertSame(4, DB::table('journal_entries')->whereNotNull('reverses_entry_id')->count());
        foreach (DB::table('journal_entries')->whereNotNull('reverses_entry_id')->get() as $reversal) {
            $originalLines = DB::table('journal_lines')->where('journal_entry_id', $reversal->reverses_entry_id)->orderBy('id')->get();
            $reversedLines = DB::table('journal_lines')->where('journal_entry_id', $reversal->id)->orderBy('id')->get();
            $this->assertCount($originalLines->count(), $reversedLines);
            foreach ($originalLines as $index => $line) {
                $this->assertEquals($line->accounting_account_id, $reversedLines[$index]->accounting_account_id);
                $this->assertEquals($line->debit, $reversedLines[$index]->credit);
                $this->assertEquals($line->credit, $reversedLines[$index]->debit);
            }
        }
        $this->assertSame(0, (int) DB::table('journal_lines')->selectRaw('SUM(debit) - SUM(credit) as balance')->value('balance'));
        $this->actingAs($approver)->get(route('hr.payroll.payslip', [$period, $lineId]))->assertNotFound();
        try {
            $payroll->voidPosted($branch, $approver, $period, '2026-12-12', 'Again', true);
            $this->fail('A voided payroll was reversed twice.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('journal_entries', 8);
        }
        $replacement = $payroll->createPeriod($branch, $preparer, '2026-12-01', '2026-12-10');
        $this->assertNotSame($period, $replacement);
        $serviceOnly = array_fill_keys(HrPayroll::AMOUNTS, 0);
        $serviceOnly['service_charge'] = 2500;
        $payroll->saveLine($branch, $preparer, $replacement, $employee->id, $serviceOnly);
        $payroll->submit($branch, $preparer, $replacement);
        $payroll->approve($branch, $approver, $replacement, '2026-12-12', $expense, $payable, $deductions, true, $serviceCharge);
        $replacementEntry = DB::table('hr_payroll_periods')->where('id', $replacement)->value('journal_entry_id');
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $replacementEntry, 'accounting_account_id' => $serviceCharge, 'debit' => 2500, 'credit' => 0]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $replacementEntry, 'accounting_account_id' => $payable, 'debit' => 0, 'credit' => 2500]);
        $this->assertDatabaseMissing('journal_lines', ['journal_entry_id' => $replacementEntry, 'accounting_account_id' => $expense]);
        setPermissionsTeamId(null);
    }

    public function test_invalid_lines_and_overlapping_periods_are_rejected(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.payroll.view', 'hr.payroll.manage']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        setPermissionsTeamId($branch->id);
        $payroll = app(HrPayroll::class);
        $period = $payroll->createPeriod($branch, $manager, '2026-12-01', '2026-12-15');
        try {
            $payroll->createPeriod($branch, $manager, '2026-12-15', '2026-12-31');
            $this->fail('Overlapping periods were allowed.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_periods', 1);
        }

        $amounts = array_fill_keys(HrPayroll::AMOUNTS, 0);
        $amounts['basic'] = 100;
        $amounts['sss'] = 101;
        try {
            $payroll->saveLine($branch, $manager, $period, $employee->id, $amounts);
            $this->fail('Deductions exceeded earnings.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_lines', 0);
        }
        setPermissionsTeamId(null);
    }

    public function test_payroll_entry_page_validates_and_saves_decimal_amounts(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.payroll.view', 'hr.payroll.manage']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        setPermissionsTeamId($branch->id);
        $period = app(HrPayroll::class)->createPeriod($branch, $manager, '2026-12-01', '2026-12-15');
        Livewire::actingAs($manager)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('employeeId', (string) $employee->id)
            ->set('amounts.basic', '100.25')
            ->set('amounts.sss', '5.10')
            ->call('saveLine')->assertHasNoErrors();
        $this->assertDatabaseHas('hr_payroll_lines', ['period_id' => $period, 'employee_id' => $employee->id, 'basic' => 10025, 'sss' => 510]);
        setPermissionsTeamId(null);
    }

    public function test_payroll_defaults_load_by_period_end_without_changing_saved_lines_or_other_amounts(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.payroll.view', 'hr.payroll.manage']);
        $viewer = $this->userWithPermissions($branch, ['hr.payroll.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        setPermissionsTeamId($branch->id);
        $payroll = app(HrPayroll::class);
        $period = $payroll->createPeriod($branch, $manager, '2026-12-01', '2026-12-15');
        $page = Livewire::actingAs($manager)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('employeeId', (string) $employee->id)->call('loadPayrollDefaults')->assertHasErrors(['employeeId']);
        foreach ([
            [$branch->id, $employee->id, '2026-12-01', 100000, 1000],
            [$branch->id, $employee->id, '2026-12-10', 120000, 2000],
            [$branch->id, $employee->id, '2026-12-10', 130000, 3000],
            [$branch->id, $employee->id, '2026-12-16', 900000, 9000],
            [$other->id, $foreign->id, '2026-12-01', 800000, 8000],
        ] as [$branchId, $employeeId, $effective, $basic, $sss]) {
            DB::table('hr_employee_payroll_defaults')->insert([
                'branch_id' => $branchId, 'employee_id' => $employeeId, 'effective_on' => $effective,
                'basic' => $basic, 'sss' => $sss, 'employer_sss' => 4000,
                'reason' => 'Reviewed', 'recorded_by' => $manager->id, 'created_at' => now(),
            ]);
        }
        $page->set('amounts.bonus', '100.00')->set('amounts.service_charge', '25.00')
            ->call('loadPayrollDefaults')->assertHasNoErrors()->assertSet('amounts.basic', '1300.00')
            ->assertSet('amounts.sss', '30.00')->assertSet('amounts.employer_sss', '40.00')
            ->assertSet('amounts.bonus', '100.00')->assertSet('amounts.service_charge', '25.00')
            ->call('saveLine')->assertHasNoErrors();
        $this->assertDatabaseHas('hr_payroll_lines', ['period_id' => $period, 'employee_id' => $employee->id, 'basic' => 130000, 'sss' => 3000, 'bonus' => 10000]);
        DB::table('hr_employee_payroll_defaults')->insert([
            'branch_id' => $branch->id, 'employee_id' => $employee->id, 'effective_on' => '2026-12-15',
            'basic' => 140000, 'reason' => 'Revision', 'recorded_by' => $manager->id, 'created_at' => now(),
        ]);
        $page->set('employeeId', '')->set('employeeId', (string) $employee->id)->assertSet('amounts.basic', '1300.00')
            ->call('loadPayrollDefaults')->assertSet('amounts.basic', '1400.00');
        $this->assertDatabaseHas('hr_payroll_lines', ['period_id' => $period, 'employee_id' => $employee->id, 'basic' => 130000]);
        $page->set('employeeId', (string) $foreign->id)->call('loadPayrollDefaults')->assertHasErrors(['employeeId']);
        Livewire::actingAs($viewer)->test('pages::hr.payroll.period', ['period' => $period])->call('loadPayrollDefaults')->assertForbidden();
        $payroll->submit($branch, $manager, $period);
        Livewire::actingAs($manager)->test('pages::hr.payroll.period', ['period' => $period])
            ->set('employeeId', (string) $employee->id)->call('loadPayrollDefaults')->assertHasErrors(['period']);
        setPermissionsTeamId(null);
    }

    public function test_payroll_snapshots_reviewed_attendance_and_locks_it_until_returned_to_draft(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $preparer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.attendance.view', 'hr.attendance.manage', 'hr.payroll.view', 'hr.payroll.manage']);
        $reviewer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.attendance.view', 'hr.attendance.approve', 'hr.payroll.view', 'hr.payroll.approve']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        setPermissionsTeamId($branch->id);
        $attendance = Livewire::actingAs($preparer)->test('pages::hr.attendance')
            ->set('workDate', '2026-12-01')->set('employeeId', (string) $employee->id)
            ->set('startsAt', '22:00')->set('endsAt', '06:00')->set('overtimeMinutes', '30')
            ->call('save')->assertHasNoErrors();
        $attendanceId = DB::table('employee_attendances')->value('id');
        $payroll = app(HrPayroll::class);
        $period = $payroll->createPeriod($branch, $preparer, '2026-12-01', '2026-12-15');
        $amounts = array_fill_keys(HrPayroll::AMOUNTS, 0);
        $amounts['basic'] = 10000;
        $payroll->saveLine($branch, $preparer, $period, $employee->id, $amounts);
        try {
            $payroll->submit($branch, $preparer, $period);
            $this->fail('Unreviewed attendance was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_snapshots', 0);
        }
        Livewire::actingAs($reviewer)->test('pages::hr.attendance')->call('approve', $attendanceId)->assertHasNoErrors();
        $payroll->submit($branch, $preparer, $period);
        $snapshot = json_decode(DB::table('hr_payroll_snapshots')->value('inputs'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(30, $snapshot['attendance'][0]['overtime_minutes']);
        Livewire::actingAs($preparer)->test('pages::hr.attendance')
            ->set('workDate', '2026-12-01')->set('employeeId', (string) $employee->id)
            ->set('status', 'absent')->call('save')->assertHasErrors(['attendance']);
        $payroll->returnToDraft($branch, $reviewer, $period, 'Correction needed');
        Livewire::actingAs($preparer)->test('pages::hr.attendance')
            ->set('workDate', '2026-12-01')->set('employeeId', (string) $employee->id)
            ->set('status', 'absent')->call('save')->assertHasNoErrors();
        $this->assertSame(30, json_decode(DB::table('hr_payroll_snapshots')->value('inputs'), true, 512, JSON_THROW_ON_ERROR)['attendance'][0]['overtime_minutes']);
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

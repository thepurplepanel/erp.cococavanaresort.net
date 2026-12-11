<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HrEmploymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_effective_employment_history_is_branch_scoped_and_salary_is_restricted(): void
    {
        $this->travelTo('2026-12-11 12:00:00');
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $other = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.employees.manage', 'hr.payroll.view', 'hr.payroll.manage']);
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id, 'hired_on' => '2026-01-01']);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        $this->actingAs($manager)->get(route('hr.employees.employment', $foreign->id))->assertNotFound();

        setPermissionsTeamId($branch->id);
        $page = Livewire::actingAs($manager)->test('pages::hr.employees.employment', ['employee' => $employee->id]);
        $page->set('effectiveOn', '2026-12-01')->set('position', 'Supervisor')->set('employmentType', 'Regular')
            ->set('status', 'active')->set('reason', 'Promotion')->call('addEmployment')->assertHasNoErrors();
        $page->set('effectiveOn', '2026-12-20')->set('position', 'Manager')->set('reason', 'Upcoming')
            ->call('addEmployment')->assertHasNoErrors();
        $page->set('salaryDate', '2026-12-01')->set('rate', '12345.67')->set('rateUnit', 'monthly')
            ->set('salaryReason', 'Reviewed')->call('addSalary')->assertHasNoErrors();
        $this->assertDatabaseHas('hr_salary_changes', ['employee_id' => $employee->id, 'rate' => 1234567]);
        $this->actingAs($viewer)->get(route('hr.employees'))->assertOk()->assertSeeText('Supervisor')->assertDontSeeText('Manager');
        $this->actingAs($viewer)->get(route('hr.employees.employment', $employee->id))->assertOk()->assertDontSeeText('12345.67');
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($viewer)->test('pages::hr.employees.employment', ['employee' => $employee->id])->call('addSalary')->assertForbidden();
        setPermissionsTeamId(null);
    }

    public function test_payroll_defaults_are_versioned_and_restricted_to_payroll_managers(): void
    {
        $branch = Branch::factory()->create(['timezone' => 'UTC']);
        $other = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.payroll.view', 'hr.payroll.manage']);
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id, 'hired_on' => '2026-01-01']);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        $foreignId = DB::table('hr_employee_payroll_defaults')->insertGetId([
            'branch_id' => $other->id, 'employee_id' => $foreign->id, 'effective_on' => '2026-01-01',
            'reason' => 'Initial', 'recorded_by' => $manager->id, 'created_at' => now(),
        ]);
        setPermissionsTeamId($branch->id);
        $page = Livewire::actingAs($manager)->test('pages::hr.employees.employment', ['employee' => $employee->id]);
        $page->set('defaultsDate', '2025-12-31')->set('defaultsReason', 'Initial')->call('addPayrollDefaults')->assertHasErrors(['defaultsDate']);
        $page->set('defaultsDate', '2026-01-01')->set('payrollDefaults.sss', '-1')->call('addPayrollDefaults')->assertHasErrors(['payrollDefaults.sss']);
        $page->set('defaultsDate', '2026-01-01')->set('payrollDefaults.basic', '3456.78')
            ->set('payrollDefaults.sss', '123.45')->set('payrollDefaults.employer_sss', '150.00')
            ->call('addPayrollDefaults')->assertHasNoErrors();
        $id = DB::table('hr_employee_payroll_defaults')->where('employee_id', $employee->id)->value('id');
        $this->assertDatabaseHas('hr_employee_payroll_defaults', ['id' => $id, 'basic' => 345678, 'sss' => 12345, 'employer_sss' => 15000]);
        $page->set('payrollDefaults.basic', '0')->call('copyPayrollDefaults', $id)->assertSet('payrollDefaults.basic', '3456.78');
        $page->set('defaultsDate', '2026-02-01')->set('defaultsReason', 'Pay update')->set('payrollDefaults.basic', '4000.00')
            ->call('addPayrollDefaults')->assertHasNoErrors();
        $this->assertDatabaseHas('hr_employee_payroll_defaults', ['employee_id' => $employee->id, 'effective_on' => '2026-02-01', 'basic' => 400000, 'sss' => 12345]);
        $page->call('copyPayrollDefaults', $foreignId)->assertNotFound();
        $this->actingAs($viewer)->get(route('hr.employees.employment', $employee->id))->assertOk()->assertDontSeeText('3456.78');
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($viewer)->test('pages::hr.employees.employment', ['employee' => $employee->id])->call('addPayrollDefaults')->assertForbidden();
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

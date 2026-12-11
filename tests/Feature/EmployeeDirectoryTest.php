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

class EmployeeDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_navigation_is_collapsed_off_hr_pages_and_expanded_on_hr_pages(): void
    {
        $branch = Branch::factory()->create();
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view']);
        $outsider = $this->userWithPermissions($branch, []);

        $dashboard = $this->actingAs($viewer)->get(route('dashboard'))->assertOk();
        $this->assertMatchesRegularExpression('/<details id="sidebar-hr-menu" class="group"\s*>/', $dashboard->getContent());
        $dashboard->assertSee('href="'.route('hr.employees').'"', false)->assertDontSee('href="'.route('hr.payroll').'"', false);

        $employees = $this->actingAs($viewer)->get(route('hr.employees'))->assertOk();
        $this->assertMatchesRegularExpression('/<details id="sidebar-hr-menu" class="group"\s+open\s*>/', $employees->getContent());
        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('hr.employees'), '/').'"\s+class="active"\s+aria-current="page"/', $employees->getContent());
        $this->actingAs($outsider)->get(route('dashboard'))->assertOk()->assertDontSee('id="sidebar-hr-menu"', false);
        setPermissionsTeamId(null);
    }

    public function test_directory_is_restricted_to_the_current_branch_and_requires_permission(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view']);
        $outsider = $this->userWithPermissions($branch, []);
        $local = Employee::factory()->create(['branch_id' => $branch->id, 'first_name' => 'LocalPerson']);
        $foreign = Employee::factory()->create(['branch_id' => $other->id, 'first_name' => 'ForeignPerson']);

        $this->actingAs($outsider)->get(route('hr.employees'))->assertForbidden();
        $this->actingAs($viewer)->get(route('hr.employees'))->assertOk()->assertSeeText('LocalPerson')->assertDontSeeText('ForeignPerson');
        $this->actingAs($viewer)->get(route('hr.employees.create'))->assertForbidden();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.employees.manage']);
        $this->actingAs($manager)->get(route('hr.employees.edit', $foreign->id))->assertNotFound();
        $this->actingAs($manager)->get(route('hr.employees.edit', $local->id))->assertOk();
        setPermissionsTeamId(null);
    }

    public function test_employee_actions_are_grouped_and_respect_permissions(): void
    {
        $branch = Branch::factory()->create();
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view']);
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.employees.manage', 'hr.employees.sensitive.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id, 'first_name' => 'Jane', 'last_name' => 'Example']);
        $other = Employee::factory()->create(['branch_id' => $branch->id, 'first_name' => 'Other', 'last_name' => 'Example']);

        $this->actingAs($viewer)->get(route('hr.employees'))->assertOk()
            ->assertSee('aria-label="Actions for employee Jane Example"', false)
            ->assertSee('href="'.route('hr.employees.employment', $employee->id).'"', false)
            ->assertDontSee('href="'.route('hr.employees.edit', $employee->id).'"', false)
            ->assertDontSee('href="'.route('hr.employees.private-details', $employee->id).'"', false);
        $this->actingAs($manager)->get(route('hr.employees'))->assertOk()
            ->assertSee('href="'.route('hr.employees.edit', $employee->id).'"', false)
            ->assertSee('href="'.route('hr.employees.private-details', $employee->id).'"', false)
            ->assertSee('href="'.route('hr.employees.employment', $other->id).'"', false);
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($manager)->test('pages::hr.employees.index')
            ->set('search', 'Jane')->assertSee('Actions for employee Jane Example')
            ->assertDontSee('Actions for employee Other Example');
        setPermissionsTeamId(null);
    }

    public function test_manager_creates_and_edits_an_employee_with_unique_branch_number(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.employees.manage']);
        setPermissionsTeamId($branch->id);

        Livewire::actingAs($manager)->test('pages::hr.employees.form')
            ->set('employeeNumber', 'E-1')->set('firstName', 'Jane')->set('lastName', 'Doe')
            ->set('position', 'Reception')->set('employmentType', 'Regular')->set('hiredOn', '2026-01-01')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('hr.employees'));
        $employee = Employee::query()->where('branch_id', $branch->id)->firstOrFail();
        Livewire::actingAs($manager)->test('pages::hr.employees.form')
            ->set('employeeNumber', 'E-1')->set('firstName', 'Other')->set('lastName', 'Person')
            ->set('position', 'Reception')->set('employmentType', 'Regular')->set('hiredOn', '2026-01-01')
            ->call('save')->assertHasErrors(['employeeNumber']);
        Livewire::actingAs($manager)->test('pages::hr.employees.form', ['employee' => $employee->id])
            ->set('lastName', 'Smith')->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'branch_id' => $branch->id, 'last_name' => 'Smith']);
        $this->assertDatabaseHas('hr_employment_changes', ['employee_id' => $employee->id, 'position' => 'Reception', 'status' => 'active']);
        setPermissionsTeamId(null);
    }

    public function test_form_rechecks_permission_before_saving(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.employees.manage']);
        setPermissionsTeamId($branch->id);
        $form = Livewire::actingAs($manager)->test('pages::hr.employees.form');
        $manager->revokePermissionTo('hr.employees.manage');
        $form->call('save')->assertForbidden();
        $this->assertDatabaseCount('employees', 0);
        setPermissionsTeamId(null);
    }

    public function test_attendance_is_branch_scoped_and_changes_are_recorded(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.attendance.view', 'hr.attendance.manage']);
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.attendance.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        $this->actingAs($viewer)->get(route('hr.attendance'))->assertOk();

        setPermissionsTeamId($branch->id);
        Livewire::actingAs($viewer)->test('pages::hr.attendance')->call('save')->assertForbidden();
        $page = Livewire::actingAs($manager)->test('pages::hr.attendance')
            ->set('workDate', '2026-12-01')->set('employeeId', (string) $foreign->id)
            ->call('save')->assertHasErrors(['employeeId']);
        $page->set('employeeId', (string) $employee->id)->set('status', 'present')->call('save')->assertHasNoErrors();
        $page->set('status', 'half_day')->call('save')->assertHasNoErrors();
        $page->set('workDate', '')->call('save')->assertHasErrors(['workDate']);
        $this->assertDatabaseCount('employee_attendances', 1);
        $this->assertDatabaseHas('employee_attendances', ['branch_id' => $branch->id, 'employee_id' => $employee->id, 'status' => 'half_day']);
        $this->assertDatabaseCount('employee_attendance_events', 2);
        $this->assertSame('present', DB::table('employee_attendance_events')->orderByDesc('id')->value('previous_status'));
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

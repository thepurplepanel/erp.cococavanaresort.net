<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\HrLeave;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HrAttendancePlanningTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_and_holiday_edits_are_branch_scoped_and_audited(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.attendance.view', 'hr.attendance.manage']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        $this->actingAs($manager)->get(route('hr.schedules'))->assertOk();
        $this->actingAs($manager)->get(route('hr.holidays'))->assertOk();
        setPermissionsTeamId($branch->id);
        $schedule = Livewire::actingAs($manager)->test('pages::hr.schedules')
            ->set('workDate', '2026-12-01')->set('employeeId', (string) $foreign->id)
            ->set('startsAt', '22:00')->set('endsAt', '06:00')->call('save')->assertHasErrors(['employeeId']);
        $schedule->set('employeeId', (string) $employee->id)->call('save')->assertHasNoErrors()->assertSeeText('next day');
        $schedule->set('restDay', true)->call('save')->assertHasNoErrors();
        $this->assertDatabaseHas('hr_schedules', ['employee_id' => $employee->id, 'is_rest_day' => true, 'starts_at' => null]);
        $this->assertDatabaseCount('hr_schedule_events', 2);
        $holiday = Livewire::actingAs($manager)->test('pages::hr.holidays')
            ->set('holidayDate', '2026-12-25')->set('name', 'Holiday')->set('kind', 'regular')
            ->call('addHoliday')->assertHasNoErrors();
        $holiday->set('name', 'Holiday')->call('addHoliday')->assertHasErrors(['name']);
        $id = DB::table('hr_holidays')->value('id');
        $holiday->set('holidayId', (string) $id)->set('reason', 'Correction')->call('voidHoliday')->assertHasNoErrors();
        $holiday->set('name', 'Holiday')->set('kind', 'special_nonworking')->call('addHoliday')->assertHasNoErrors();
        $this->assertDatabaseCount('hr_holidays', 2);
        setPermissionsTeamId(null);
    }

    public function test_leave_approval_prevents_overlapping_and_excess_leave_and_cancellation_restores_balance(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.leave.view', 'hr.leave.manage', 'hr.leave.approve']);
        $reviewer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.leave.view', 'hr.leave.approve']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $this->actingAs($manager)->get(route('hr.leave'))->assertOk();
        setPermissionsTeamId($branch->id);
        $leave = app(HrLeave::class);
        $leave->setAllowance($branch, $manager, $employee->id, 2026, 'vacation', 4);
        $leave->request($branch, $manager, $employee->id, 'vacation', '2026-12-01', '2026-12-01', 2);
        $first = DB::table('hr_leave_requests')->value('id');
        try {
            $leave->review($branch, $manager, $first, true, '');
            $this->fail('Requester approved their own leave.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('hr_leave_requests', ['id' => $first, 'status' => 'pending']);
        }
        try {
            $leave->request($branch, $manager, $employee->id, 'sick', '2026-12-01', '2026-12-01', 1);
            $this->fail('Overlapping requests were accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_leave_requests', 1);
        }
        $leave->review($branch, $reviewer, $first, true, '');
        $leave->request($branch, $manager, $employee->id, 'vacation', '2026-12-02', '2026-12-03', 3);
        $second = DB::table('hr_leave_requests')->max('id');
        try {
            $leave->review($branch, $reviewer, $second, true, '');
            $this->fail('Excess leave was approved.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('hr_leave_requests', ['id' => $second, 'status' => 'pending']);
        }
        $leave->cancel($branch, $reviewer, $first, 'Cancelled');
        $leave->review($branch, $reviewer, $second, true, '');
        $this->assertDatabaseHas('hr_leave_requests', ['id' => $second, 'status' => 'approved']);
        $this->assertDatabaseCount('hr_leave_events', 5);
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

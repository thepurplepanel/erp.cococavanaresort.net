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

class HrReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_type_permissions_branch_isolation_and_csv_formula_protection(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $viewer = $this->userWithPermissions($branch, ['hr.reports.view', 'hr.payroll.view']);
        $attendanceViewer = $this->userWithPermissions($branch, ['hr.reports.view', 'hr.employees.view', 'hr.attendance.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        foreach ([[$branch, $employee, '=Unsafe'], [$other, $foreign, 'ForeignEmployee']] as [$owner, $person, $name]) {
            $period = DB::table('hr_payroll_periods')->insertGetId([
                'branch_id' => $owner->id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-15', 'status' => 'approved',
                'created_by' => $viewer->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('hr_payroll_lines')->insert([
                'period_id' => $period, 'employee_id' => $person->id, 'employee_name' => $name, 'employee_number' => 'E1',
                'basic' => 10000, 'sss' => 500, 'recorded_by' => $viewer->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $filters = ['type' => 'payroll', 'from' => '2026-12-01', 'to' => '2026-12-31'];
        $this->actingAs($attendanceViewer)->get(route('hr.reports.export', $filters))->assertForbidden();
        $this->actingAs($viewer)->get(route('hr.reports.print', $filters))->assertOk()->assertSeeText('=Unsafe')->assertDontSeeText('ForeignEmployee')
            ->assertHeader('Cache-Control', 'no-store, private');
        $csv = $this->actingAs($viewer)->get(route('hr.reports.export', $filters))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=Unsafe", $csv);
        $this->assertStringNotContainsString('ForeignEmployee', $csv);
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($viewer)->test('pages::hr.reports')->set('type', 'payroll')
            ->set('from', '2026-12-01')->set('to', '2026-12-31')->call('apply')
            ->assertHasNoErrors()->assertSee('=Unsafe')->assertDontSee('ForeignEmployee');
        Livewire::actingAs($attendanceViewer)->test('pages::hr.reports')->set('type', 'payroll')
            ->set('from', '2026-12-01')->set('to', '2026-12-31')->call('apply')->assertForbidden();
        setPermissionsTeamId(null);
    }

    public function test_attendance_and_leave_reports_filter_dates_and_require_their_own_permissions(): void
    {
        $branch = Branch::factory()->create();
        $viewer = $this->userWithPermissions($branch, ['hr.reports.view', 'hr.employees.view', 'hr.attendance.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id, 'first_name' => 'Visible', 'last_name' => 'Worker']);
        DB::table('employee_attendances')->insert([
            'branch_id' => $branch->id, 'employee_id' => $employee->id, 'work_date' => '2026-12-03',
            'status' => 'present', 'recorded_by' => $viewer->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('hr_leave_requests')->insert([
            'branch_id' => $branch->id, 'employee_id' => $employee->id, 'leave_type' => 'vacation',
            'starts_on' => '2026-12-05', 'ends_on' => '2026-12-06', 'half_days' => 4,
            'status' => 'approved', 'requested_by' => $viewer->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $filters = ['type' => 'attendance', 'from' => '2026-12-01', 'to' => '2026-12-04'];
        $this->actingAs($viewer)->get(route('hr.reports.print', $filters))->assertOk()->assertSeeText('Visible Worker');
        $this->actingAs($viewer)->get(route('hr.reports.print', array_merge($filters, ['from' => '2026-12-04'])))
            ->assertOk()->assertDontSeeText('Visible Worker');
        $this->actingAs($viewer)->get(route('hr.reports.print', array_merge($filters, ['type' => 'leave'])))
            ->assertForbidden();
        setPermissionsTeamId($branch->id);
        $viewer->givePermissionTo('hr.leave.view');
        setPermissionsTeamId(null);
        $this->actingAs($viewer)->get(route('hr.reports.print', [
            'type' => 'leave', 'from' => '2026-12-06', 'to' => '2026-12-10',
        ]))->assertOk()->assertSeeText('Visible Worker')->assertSeeText('vacation');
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

<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use App\Services\HrBonuses;
use App\Services\HrPayroll;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class HrBonusTest extends TestCase
{
    use RefreshDatabase;

    public function test_thirteenth_month_estimate_and_reviewed_award_cannot_be_submitted_twice(): void
    {
        $branch = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.payroll.view', 'hr.payroll.manage', 'hr.bonuses.view', 'hr.bonuses.manage', 'hr.bonuses.approve']);
        $reviewer = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.payroll.view', 'hr.bonuses.view', 'hr.bonuses.approve']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $existing = DB::table('hr_payroll_periods')->insertGetId([
            'branch_id' => $branch->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-15', 'status' => 'approved',
            'created_by' => $manager->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('hr_payroll_lines')->insert([
            'period_id' => $existing, 'employee_id' => $employee->id, 'employee_name' => 'Example', 'employee_number' => 'E1',
            'basic' => 120000, 'premium' => 30000, 'recorded_by' => $manager->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        setPermissionsTeamId($branch->id);
        $bonuses = app(HrBonuses::class);
        $this->assertSame(['basic' => 120000, 'estimate' => 10000, 'awarded' => 0, 'remaining' => 10000], $bonuses->estimate($branch, $manager, $employee->id, 2026));
        $bonuses->request($branch, $manager, $employee->id, 'thirteenth', 2026, 5000, 'First portion', '');
        $awardId = DB::table('hr_bonus_awards')->value('id');
        try {
            $bonuses->request($branch, $manager, $employee->id, 'thirteenth', 2026, 6000, 'Second portion', '');
            $this->fail('An unexplained excess award was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_bonus_awards', 1);
        }
        try {
            $bonuses->review($branch, $manager, $awardId, true, '');
            $this->fail('The award requester approved it.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('hr_bonus_awards', ['id' => $awardId, 'status' => 'pending']);
        }
        $bonuses->review($branch, $reviewer, $awardId, true, '');
        $this->actingAs($reviewer)->get(route('hr.bonuses'))->assertOk()->assertSeeText('First portion');
        setPermissionsTeamId($branch->id);
        $payroll = app(HrPayroll::class);
        $first = $payroll->createPeriod($branch, $manager, '2026-02-01', '2026-02-15');
        $second = $payroll->createPeriod($branch, $manager, '2026-02-16', '2026-02-28');
        $amounts = array_fill_keys(HrPayroll::AMOUNTS, 0);
        $amounts['basic'] = 10000;
        $amounts['bonus'] = 4999;
        try {
            $payroll->saveLine($branch, $manager, $first, $employee->id, $amounts, null, $awardId);
            $this->fail('A bonus line smaller than its linked award was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('hr_payroll_lines', 1);
        }
        $amounts['bonus'] = 5000;
        $payroll->saveLine($branch, $manager, $first, $employee->id, $amounts, null, $awardId);
        $payroll->saveLine($branch, $manager, $second, $employee->id, $amounts, null, $awardId);
        $payroll->submit($branch, $manager, $first);
        try {
            $payroll->submit($branch, $manager, $second);
            $this->fail('The same award was submitted in two payrolls.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('hr_payroll_periods', ['id' => $second, 'status' => 'draft']);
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

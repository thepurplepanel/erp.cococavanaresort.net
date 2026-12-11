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

class HrPrivateDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_details_are_encrypted_and_require_separate_permissions(): void
    {
        $branch = Branch::factory()->create();
        $other = Branch::factory()->create();
        $manager = $this->userWithPermissions($branch, ['hr.employees.view', 'hr.employees.sensitive.view', 'hr.employees.sensitive.manage']);
        $viewer = $this->userWithPermissions($branch, ['hr.employees.view']);
        $employee = Employee::factory()->create(['branch_id' => $branch->id]);
        $foreign = Employee::factory()->create(['branch_id' => $other->id]);
        $this->actingAs($viewer)->get(route('hr.employees.private-details', $employee->id))->assertForbidden();
        $this->actingAs($manager)->get(route('hr.employees.private-details', $foreign->id))->assertNotFound();
        setPermissionsTeamId($branch->id);
        Livewire::actingAs($manager)->test('pages::hr.employees.private-details', ['employee' => $employee->id])
            ->set('sssNumber', 'TEST-123')->set('bankAccount', 'EXAMPLE-456')->call('save')->assertHasNoErrors();
        $details = DB::table('hr_employee_private_details')->where('employee_id', $employee->id)->first();
        $this->assertNotSame('TEST-123', $details->sss_number);
        $this->assertNotSame('EXAMPLE-456', $details->bank_account);
        $this->assertStringNotContainsString('TEST-123', DB::table('hr_employee_private_events')->value('fields'));
        $this->actingAs($manager)->get(route('hr.employees.private-details', $employee->id))->assertOk()->assertSee('TEST-123');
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

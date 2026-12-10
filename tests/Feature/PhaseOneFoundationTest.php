<?php

namespace Tests\Feature;

use App\Http\Middleware\SetCurrentBranch;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhaseOneFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unassigned_user_can_open_setup_and_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('setup'))
            ->assertOk()
            ->assertSeeText('Create your organization and first branch');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('setup'));
    }

    public function test_limited_branch_role_sees_only_permitted_navigation_and_routes(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        app(PermissionSeeder::class)->run();
        setPermissionsTeamId($branch->id);
        $role = Role::create(['name' => 'Settings viewer', 'guard_name' => 'web']);
        $role->givePermissionTo(Permission::query()->where('name', 'settings.view')->firstOrFail());
        $user->assignRole($role);
        setPermissionsTeamId(null);

        $response = $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('settings'))
            ->assertDontSee(route('team'));

        $sidebar = $response->getContent();

        $this->assertStringContainsString('aria-labelledby="sidebar-workspace-heading"', $sidebar);
        $this->assertStringContainsString('aria-labelledby="sidebar-administration-heading"', $sidebar);
        $this->assertStringNotContainsString('aria-labelledby="sidebar-audit-heading"', $sidebar);

        $this->get(route('settings'))->assertOk();
        $this->get(route('team'))->assertForbidden();
    }

    public function test_branch_switcher_is_hidden_for_a_single_branch_user(): void
    {
        $branch = Branch::factory()->create([
            'name' => 'Main Resort',
            'code' => 'MAIN',
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        $response = $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk();

        $html = $response->getContent();
        $sidebarStart = strpos($html, '<aside id="sidebar"');
        $headerStart = strpos($html, '<header id="header"');

        $this->assertNotFalse($sidebarStart);
        $this->assertNotFalse($headerStart);
        $sidebarHtml = substr($html, $sidebarStart, $headerStart - $sidebarStart);

        $this->assertStringContainsString('Main Resort', $sidebarHtml);
        $this->assertStringNotContainsString(route('branches.switch'), $sidebarHtml);
    }

    public function test_panel_header_renders_a_theme_switcher(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-theme-toggle', false)
            ->assertSee('data-theme-icon="moon"', false)
            ->assertSee('data-theme-icon="sun"', false);
    }

    public function test_user_can_switch_to_an_assigned_branch_but_not_an_unassigned_branch(): void
    {
        $organization = Organization::factory()->create();
        $mainBranch = Branch::factory()->for($organization)->create([
            'name' => 'Main Resort',
            'code' => 'MAIN',
        ]);
        $northBranch = Branch::factory()->for($organization)->create([
            'name' => 'North Resort',
            'code' => 'NORTH',
        ]);
        $unassignedBranch = Branch::factory()->for($organization)->create([
            'name' => 'South Resort',
            'code' => 'SOUTH',
        ]);
        $user = User::factory()->create();
        $user->branches()->attach([$mainBranch->id, $northBranch->id]);
        $user->switchToBranch($mainBranch);

        $response = $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('North Resort')
            ->assertSee(route('branches.switch'));

        $html = $response->getContent();
        $sidebarStart = strpos($html, '<aside id="sidebar"');
        $headerStart = strpos($html, '<header id="header"');

        $this->assertNotFalse($sidebarStart);
        $this->assertNotFalse($headerStart);
        $sidebarHtml = substr($html, $sidebarStart, $headerStart - $sidebarStart);
        $headerHtml = substr($html, $headerStart, strpos($html, '</header>', $headerStart) - $headerStart);

        $this->assertStringContainsString('branch-switcher', $sidebarHtml);
        $this->assertStringNotContainsString('branch-switcher', $headerHtml);

        $this->post(route('branches.switch'), ['branch_id' => $northBranch->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame($northBranch->id, $user->fresh()->current_branch_id);

        $this->post(route('branches.switch'), ['branch_id' => $unassignedBranch->id])
            ->assertNotFound();

        $this->assertSame($northBranch->id, $user->fresh()->current_branch_id);
    }

    public function test_users_can_switch_only_to_an_assigned_branch(): void
    {
        $organization = Organization::factory()->create(['name' => 'Cococavana']);
        $assignedBranch = Branch::factory()->for($organization)->create([
            'name' => 'Main',
            'code' => 'MAIN',
        ]);
        $unassignedBranch = Branch::factory()->for($organization)->create([
            'name' => 'North',
            'code' => 'NORTH',
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($assignedBranch);

        $user->switchToBranch($assignedBranch);

        $this->assertSame($assignedBranch->id, $user->fresh()->current_branch_id);
        $this->assertDatabaseHas('activity_log', [
            'branch_id' => $assignedBranch->id,
            'subject_type' => User::class,
            'subject_id' => $user->id,
            'event' => 'updated',
        ]);

        try {
            $user->switchToBranch($unassignedBranch);
            $this->fail('Switching to an unassigned branch should be forbidden.');
        } catch (AuthorizationException) {
            $this->assertSame($assignedBranch->id, $user->fresh()->current_branch_id);
        }
    }

    public function test_roles_and_permissions_are_scoped_to_the_active_branch(): void
    {
        $organization = Organization::factory()->create(['name' => 'Cococavana']);
        $mainBranch = Branch::factory()->for($organization)->create([
            'name' => 'Main',
            'code' => 'MAIN',
        ]);
        $northBranch = Branch::factory()->for($organization)->create([
            'name' => 'North',
            'code' => 'NORTH',
        ]);
        $user = User::factory()->create();
        $user->branches()->attach([$mainBranch->id, $northBranch->id]);
        $permission = Permission::create([
            'name' => 'reservations.view',
            'guard_name' => 'web',
        ]);

        setPermissionsTeamId($mainBranch->id);
        $mainRole = Role::create(['name' => 'manager', 'guard_name' => 'web']);
        $mainRole->givePermissionTo($permission);
        $user->assignRole($mainRole);
        $user->givePermissionTo($permission);
        $this->assertTrue($user->can('reservations.view'));

        setPermissionsTeamId($northBranch->id);
        $northRole = Role::create(['name' => 'manager', 'guard_name' => 'web']);
        $user->assignRole($northRole);
        $user->refresh();

        $this->assertTrue($user->hasRole('manager'));
        $this->assertFalse($user->can('reservations.view'));
    }

    public function test_current_branch_middleware_sets_and_restores_the_permission_team(): void
    {
        $organization = Organization::factory()->create(['name' => 'Cococavana']);
        $branch = Branch::factory()->for($organization)->create([
            'name' => 'Main',
            'code' => 'MAIN',
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        $request = Request::create('/dashboard');
        $request->setUserResolver(fn (): User => $user);
        $response = response()->noContent();

        $result = app(SetCurrentBranch::class)->handle(
            $request,
            function () use ($branch, $response) {
                $this->assertSame($branch->id, getPermissionsTeamId());

                return $response;
            },
        );

        $this->assertSame($response, $result);
        $this->assertNull(getPermissionsTeamId());
    }

    public function test_authenticated_routes_reject_a_branch_not_assigned_to_the_user(): void
    {
        $branch = Branch::factory()->create();
        $user = User::factory()->create();
        $user->forceFill(['current_branch_id' => $branch->id])->save();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertForbidden();
    }

    public function test_branch_settings_are_json_cast_and_audited(): void
    {
        $organization = Organization::factory()->create(['name' => 'Cococavana']);
        $branch = Branch::factory()->for($organization)->create([
            'name' => 'Main',
            'code' => 'MAIN',
        ]);

        $setting = Setting::factory()->for($branch)->create([
            'key' => 'night_check_in',
            'value' => '14:00',
        ]);

        $this->assertSame('14:00', $setting->value);
        $this->assertDatabaseHas('activity_log', [
            'branch_id' => $branch->id,
            'subject_type' => Setting::class,
            'subject_id' => $setting->id,
            'event' => 'created',
        ]);
    }
}

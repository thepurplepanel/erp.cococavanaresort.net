<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Models\Branch;
use App\Models\Guest;
use App\Models\Organization;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private function grantBranchPermissions(User $user, Branch $branch, array $permissions): void
    {
        app(PermissionSeeder::class)->run();
        setPermissionsTeamId($branch->getKey());
        $user->givePermissionTo(Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', $permissions)
            ->get());
        setPermissionsTeamId(null);
    }

    public function test_dashboard_displays_only_the_current_users_workspace_summary(): void
    {
        $organization = Organization::factory()->create(['name' => 'Cococavana']);
        $branch = Branch::factory()->for($organization)->create([
            'name' => 'Lagoon Villa',
            'is_active' => true,
        ]);
        $user = User::factory()->create(['name' => 'Resort Admin']);
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        $this->grantBranchPermissions($user, $branch, ['users.view', 'settings.view', 'activity-log.view']);

        $teamMember = User::factory()->create(['name' => 'Front Desk']);
        $teamMember->branches()->attach($branch);
        Setting::factory()->for($branch)->create(['key' => 'check_in_time']);

        $hiddenOrganization = Organization::factory()->create();
        $hiddenBranch = Branch::factory()->for($hiddenOrganization)->create([
            'name' => 'Hidden Harbor',
        ]);
        $hiddenTeamMember = User::factory()->create(['name' => 'Unassigned User']);
        $hiddenTeamMember->branches()->attach($hiddenBranch);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Lagoon Villa')
            ->assertSee('aria-label="Assigned branches: 1"', false)
            ->assertSee('aria-label="Team members: 2"', false)
            ->assertSee('aria-label="Branch settings: 1"', false)
            ->assertDontSee('Hidden Harbor')
            ->assertDontSee('Unassigned User');
    }

    public function test_dashboard_shows_branch_setup_guidance_when_user_has_no_branch_access(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No branch access yet')
            ->assertSee('Ask an administrator to assign an active branch')
            ->assertSee('aria-label="Assigned branches: 0"', false)
            ->assertDontSee('aria-label="Team members', false);
    }

    public function test_dashboard_hides_metrics_the_user_lacks_permission_to_view(): void
    {
        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create(['is_active' => true]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        Setting::factory()->for($branch)->create(['key' => 'check_in_time']);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('aria-label="Assigned branches: 1"', false)
            ->assertDontSee('aria-label="Team members', false)
            ->assertDontSee('aria-label="Branch settings', false)
            ->assertDontSee('aria-label="Activity this week', false)
            ->assertDontSee('Recent activity')
            ->assertDontSee('Permission rules');

        $this->grantBranchPermissions($user, $branch, ['settings.view', 'roles.view']);

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('aria-label="Branch settings: 1"', false)
            ->assertSee('Permission rules')
            ->assertDontSee('aria-label="Team members', false)
            ->assertDontSee('Recent activity');
    }

    public function test_dashboard_hides_front_desk_data_from_users_without_reservation_view_permission(): void
    {
        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create([
            'is_active' => true,
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        $guest = Guest::factory()->for($organization)->create();
        Reservation::factory()->for($branch)->for($guest)->create([
            'code' => 'RES-PRIVATE',
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Front desk today')
            ->assertDontSee('RES-PRIVATE');
    }

    public function test_dashboard_shows_branch_scoped_front_desk_snapshot_to_reservation_viewers(): void
    {
        $this->travelTo(now()->startOfDay());

        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create([
            'is_active' => true,
        ]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);

        app(PermissionSeeder::class)->run();
        setPermissionsTeamId($branch->getKey());
        $user->givePermissionTo(Permission::query()
            ->where('guard_name', 'web')
            ->where('name', 'reservations.view')
            ->firstOrFail());
        setPermissionsTeamId(null);

        $guest = Guest::factory()->for($organization)->create([
            'first_name' => 'Ava',
            'last_name' => 'Ng',
        ]);
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();
        $dayAfterTomorrow = now()->addDays(2)->toDateString();

        Reservation::factory()->for($branch)->for($guest)->create([
            'code' => 'RES-TODAY',
            'status' => ReservationStatus::Pending,
            'check_in' => $today,
            'check_out' => $tomorrow,
        ]);
        Reservation::factory()->for($branch)->for($guest)->create([
            'code' => 'RES-NEXT',
            'status' => ReservationStatus::Confirmed,
            'check_in' => $tomorrow,
            'check_out' => $dayAfterTomorrow,
        ]);
        Reservation::factory()->for($branch)->for($guest)->create([
            'code' => 'RES-DEPARTURE',
            'status' => ReservationStatus::CheckedIn,
            'check_in' => now()->subDay()->toDateString(),
            'check_out' => $today,
        ]);
        Reservation::factory()->for($branch)->for($guest)->create([
            'code' => 'RES-CANCELLED',
            'status' => ReservationStatus::Cancelled,
            'check_in' => $today,
            'check_out' => $tomorrow,
        ]);

        Room::factory()->for($branch)->create(['number' => '101']);
        $blockedRoom = Room::factory()->for($branch)->create(['number' => '102']);
        $branch->roomBlocks()->create([
            'room_id' => $blockedRoom->getKey(),
            'block_date' => $today,
            'period' => 'am',
        ]);

        $otherOrganization = Organization::factory()->create();
        $otherBranch = Branch::factory()->for($otherOrganization)->create();
        $otherGuest = Guest::factory()->for($otherOrganization)->create();
        Reservation::factory()->for($otherBranch)->for($otherGuest)->create([
            'code' => 'RES-OTHER',
            'check_in' => $today,
            'check_out' => $tomorrow,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Front desk today')
            ->assertSee('aria-label="Arrivals today: 1"', false)
            ->assertSee('aria-label="Guests in house: 1"', false)
            ->assertSee('aria-label="Departures today: 1"', false)
            ->assertSee('aria-label="Rooms open all day: 1"', false)
            ->assertSee('2 reservations arriving in the next 7 days')
            ->assertSee('RES-TODAY')
            ->assertSee('RES-NEXT')
            ->assertSee('Ava Ng')
            ->assertDontSee('RES-CANCELLED')
            ->assertDontSee('RES-OTHER');
    }
}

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
use Carbon\CarbonImmutable;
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
            ->assertDontSee('Arrivals by day')
            ->assertDontSee('Room availability today')
            ->assertDontSee('RES-PRIVATE');
    }

    public function test_dashboard_graphs_show_branch_scoped_arrivals_and_room_availability(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-16 10:00:00'));

        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create(['is_active' => true]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        $this->grantBranchPermissions($user, $branch, ['reservations.view']);

        $guest = Guest::factory()->for($organization)->create();
        Reservation::factory()->for($branch)->for($guest)->count(2)->create([
            'status' => ReservationStatus::Confirmed,
            'check_in' => '2026-03-16',
            'check_out' => '2026-03-17',
        ]);
        Reservation::factory()->for($branch)->for($guest)->create([
            'status' => ReservationStatus::Pending,
            'check_in' => '2026-03-23',
            'check_out' => '2026-03-24',
        ]);
        Reservation::factory()->for($branch)->for($guest)->create([
            'status' => ReservationStatus::Cancelled,
            'check_in' => '2026-03-16',
            'check_out' => '2026-03-17',
        ]);
        Reservation::factory()->for($branch)->for($guest)->create([
            'check_in' => '2026-03-24',
            'check_out' => '2026-03-25',
        ]);

        Room::factory()->for($branch)->create();
        $blockedRoom = Room::factory()->for($branch)->create();
        $unavailableRoom = Room::factory()->for($branch)->create(['status' => 'out_of_order']);
        Room::factory()->for($branch)->create(['is_active' => false]);
        foreach ([$blockedRoom, $unavailableRoom] as $room) {
            $branch->roomBlocks()->create([
                'room_id' => $room->getKey(),
                'block_date' => '2026-03-16',
                'period' => 'am',
            ]);
        }

        $otherBranch = Branch::factory()->for($organization)->create();
        Reservation::factory()->for($otherBranch)->for($guest)->create([
            'check_in' => '2026-03-16',
            'check_out' => '2026-03-17',
        ]);
        Room::factory()->for($otherBranch)->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('aria-label="Mon, Mar 16: 2 arrivals"', false)
            ->assertSee('aria-label="Tue, Mar 17: 0 arrivals"', false)
            ->assertSee('aria-label="Mon, Mar 23: 1 arrival"', false)
            ->assertDontSee('aria-label="Tue, Mar 24:', false)
            ->assertSee('3 reservations arriving today and in the next 7 days')
            ->assertSee('3 active rooms')
            ->assertSee('aria-label="Open all day: 1 room"', false)
            ->assertSee('aria-label="Reserved or blocked for a period: 1 room"', false)
            ->assertSee('aria-label="Unavailable room status: 1 room"', false);
    }

    public function test_dashboard_graphs_explain_when_no_arrivals_or_active_rooms_exist(): void
    {
        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create(['is_active' => true]);
        $user = User::factory()->create();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        $this->grantBranchPermissions($user, $branch, ['reservations.view']);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No pending or confirmed arrivals in this period.')
            ->assertSee('No active rooms in this branch.');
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
            ->assertSee('2 reservations arriving today and in the next 7 days')
            ->assertSee('RES-TODAY')
            ->assertSee('RES-NEXT')
            ->assertSee('Ava Ng')
            ->assertDontSee('RES-CANCELLED')
            ->assertDontSee('RES-OTHER');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertSee('aria-label="Team members: 0"', false);
    }
}

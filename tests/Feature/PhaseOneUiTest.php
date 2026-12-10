<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhaseOneUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_run_setup_creates_a_branch_administrator(): void
    {
        $user = User::factory()->create(['name' => 'Workspace Owner']);

        Livewire::actingAs($user)
            ->test('pages::setup')
            ->assertSet('timezone', 'Asia/Manila')
            ->assertSet('currency', 'PHP')
            ->set('organizationName', 'Coco Cava')
            ->set('legalName', 'Coco Cava Resort Inc.')
            ->set('branchName', 'Main Resort')
            ->set('branchCode', 'main')
            ->set('currency', 'php')
            ->call('createWorkspace')
            ->assertRedirect(route('dashboard'));

        $branch = Branch::query()->where('code', 'MAIN')->firstOrFail();
        $this->assertSame('Asia/Manila', $branch->timezone);
        $this->assertSame('PHP', $branch->currency);
        $this->assertDatabaseHas('organizations', ['name' => 'Coco Cava']);
        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $branch->id,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('roles', [
            'name' => 'Administrator',
            'branch_id' => $branch->id,
        ]);

        setPermissionsTeamId($branch->id);
        $this->assertTrue($user->fresh()->can('branches.manage'));
        setPermissionsTeamId(null);
    }

    public function test_branch_manager_can_create_a_branch_with_scoped_administrator_access(): void
    {
        Storage::fake('public');

        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create(['code' => 'MAIN']);
        $previousLogoPath = 'branches/'.$branch->getKey().'/logos/previous.png';
        Storage::disk('public')->put($previousLogoPath, 'previous logo');
        $branch->update(['logo_path' => $previousLogoPath]);
        $user = User::factory()->create();
        $this->makeBranchAdministrator($user, $branch);

        $this->actingAs($user)->get(route('branches'))->assertOk();
        $this->get(route('branches.create'))->assertOk();
        $this->get(route('branches.edit', $branch))->assertOk();
        $this->get(route('branches.organization.edit'))->assertOk();

        Livewire::actingAs($user)
            ->test('pages::branches.form', ['branch' => $branch])
            ->assertSee(Storage::disk('public')->url($previousLogoPath), false)
            ->set('branchAddress', '1 Resort Way')
            ->set('branchPhone', '+63 900 000 0000')
            ->set('branchEmail', 'main@example.test')
            ->set('branchFacebookUrl', 'https://facebook.com/cococavana')
            ->set('branchInstagramUrl', 'https://instagram.com/cococavana')
            ->set('branchTiktokUrl', 'https://tiktok.com/@cococavana')
            ->set('branchMessengerUrl', 'https://m.me/cococavana')
            ->set('branchWhatsappUrl', 'https://wa.me/639000000000')
            ->set('branchViberUrl', 'https://invite.viber.com/cococavana')
            ->set('branchLogo', UploadedFile::fake()->image('main-logo.png', 500, 200))
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test('pages::branches.form')
            ->set('branchName', 'North Resort')
            ->set('branchCode', 'north')
            ->set('branchAddress', '2 North Road')
            ->set('branchPhone', '+63 900 000 0001')
            ->set('branchEmail', 'north@example.test')
            ->set('branchLogo', UploadedFile::fake()->image('north-logo.png', 600, 240))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('branches', [
            'id' => $branch->id,
            'address' => '1 Resort Way',
            'phone' => '+63 900 000 0000',
            'email' => 'main@example.test',
            'facebook_url' => 'https://facebook.com/cococavana',
            'instagram_url' => 'https://instagram.com/cococavana',
            'tiktok_url' => 'https://tiktok.com/@cococavana',
            'messenger_url' => 'https://m.me/cococavana',
            'whatsapp_url' => 'https://wa.me/639000000000',
            'viber_url' => 'https://invite.viber.com/cococavana',
        ]);
        $updatedBranch = $branch->fresh();
        $this->assertNotSame($previousLogoPath, $updatedBranch->logo_path);
        Storage::disk('public')->assertExists($updatedBranch->logo_path);
        Storage::disk('public')->assertMissing($previousLogoPath);

        $newBranch = Branch::query()->where('code', 'NORTH')->firstOrFail();
        $this->assertSame($organization->id, $newBranch->organization_id);
        $this->assertSame('2 North Road', $newBranch->address);
        $this->assertSame('+63 900 000 0001', $newBranch->phone);
        $this->assertSame('north@example.test', $newBranch->email);
        $this->assertSame('Asia/Manila', $newBranch->timezone);
        $this->assertSame('PHP', $newBranch->currency);
        Storage::disk('public')->assertExists($newBranch->logo_path);
        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $newBranch->id,
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('roles', [
            'name' => 'Administrator',
            'branch_id' => $newBranch->id,
        ]);
    }

    public function test_branch_social_links_reject_non_https_urls(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);

        Livewire::actingAs($manager)
            ->test('pages::branches.form', ['branch' => $branch])
            ->set('branchFacebookUrl', 'http://facebook.com/cococavana')
            ->call('save')
            ->assertHasErrors(['branchFacebookUrl']);

        $this->assertNull($branch->fresh()->facebook_url);
    }

    public function test_branch_logo_rejects_non_image_uploads(): void
    {
        Storage::fake('public');

        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);

        Livewire::actingAs($manager)
            ->test('pages::branches.form', ['branch' => $branch])
            ->set('branchLogo', UploadedFile::fake()->create('logo.txt', 20, 'text/plain'))
            ->call('save')
            ->assertHasErrors(['branchLogo']);

        $this->assertNull($branch->fresh()->logo_path);
    }

    public function test_branch_logo_requires_minimum_image_dimensions(): void
    {
        Storage::fake('public');

        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);

        Livewire::actingAs($manager)
            ->test('pages::branches.form', ['branch' => $branch])
            ->set('branchLogo', UploadedFile::fake()->image('small-logo.png', 80, 40))
            ->call('save')
            ->assertHasErrors(['branchLogo']);

        $this->assertNull($branch->fresh()->logo_path);
    }

    public function test_branch_logo_rejects_files_over_the_size_limit(): void
    {
        Storage::fake('public');

        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);

        Livewire::actingAs($manager)
            ->test('pages::branches.form', ['branch' => $branch])
            ->set('branchLogo', UploadedFile::fake()->image('large-logo.png', 500, 200)->size(2049))
            ->call('save')
            ->assertHasErrors(['branchLogo']);

        $this->assertNull($branch->fresh()->logo_path);
    }

    public function test_team_manager_can_assign_an_existing_user_to_the_active_branch(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);
        $member = User::factory()->create(['email' => 'staff@example.test']);
        $role = Role::query()->where('branch_id', $branch->id)->where('name', 'Administrator')->firstOrFail();
        setPermissionsTeamId(null);

        Livewire::actingAs($manager)
            ->test('pages::team.form')
            ->set('existingEmail', $member->email)
            ->set('roleId', (string) $role->id)
            ->call('addMember')
            ->assertHasNoErrors();

        $this->assertNull(getPermissionsTeamId());
        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $branch->id,
            'user_id' => $member->id,
        ]);
        $this->assertDatabaseHas('model_has_roles', [
            'branch_id' => $branch->id,
            'model_id' => $member->id,
            'role_id' => $role->id,
            'model_type' => User::class,
        ]);
    }

    public function test_team_form_lists_only_roles_from_the_active_branch(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);
        $otherBranch = Branch::factory()->create(['code' => 'NORTH']);

        Role::create([
            'name' => 'North Branch Clerk',
            'guard_name' => 'web',
            'branch_id' => $otherBranch->id,
        ]);
        setPermissionsTeamId(null);

        Livewire::actingAs($manager)
            ->test('pages::team.form')
            ->assertSee('Administrator')
            ->assertDontSee('North Branch Clerk');
    }

    public function test_organization_manager_can_update_the_shared_organization_profile(): void
    {
        $organization = Organization::factory()->create();
        $branch = Branch::factory()->for($organization)->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);

        Livewire::actingAs($manager)
            ->test('pages::branches.organization.form')
            ->set('organizationName', 'Coco Cava Retreats')
            ->set('legalName', 'Coco Cava Hospitality Inc.')
            ->set('taxId', 'TAX-2026')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('branches'));

        $this->assertDatabaseHas('organizations', [
            'id' => $organization->id,
            'name' => 'Coco Cava Retreats',
            'legal_name' => 'Coco Cava Hospitality Inc.',
            'tax_id' => 'TAX-2026',
        ]);
    }

    public function test_team_manager_can_create_a_branch_account_with_a_role(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);
        $role = Role::query()->where('branch_id', $branch->id)->where('name', 'Administrator')->firstOrFail();
        setPermissionsTeamId(null);

        Livewire::actingAs($manager)
            ->test('pages::team.form')
            ->set('newName', 'New Staff Member')
            ->set('newEmail', 'new-staff@example.test')
            ->set('newRoleId', (string) $role->id)
            ->set('password', 'a-very-long-temporary-password')
            ->set('password_confirmation', 'a-very-long-temporary-password')
            ->call('createMember')
            ->assertHasNoErrors()
            ->assertSet('password', '')
            ->assertSet('password_confirmation', '');

        $this->assertNull(getPermissionsTeamId());
        $member = User::query()->where('email', 'new-staff@example.test')->firstOrFail();
        $this->assertSame($branch->id, $member->current_branch_id);
        $this->assertNotSame('a-very-long-temporary-password', $member->password);
        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $branch->id,
            'user_id' => $member->id,
        ]);
        $this->assertDatabaseHas('model_has_roles', [
            'branch_id' => $branch->id,
            'model_id' => $member->id,
            'role_id' => $role->id,
            'model_type' => User::class,
        ]);
    }

    public function test_role_manager_can_create_a_branch_scoped_role(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);
        $permission = Permission::query()->where('name', 'settings.view')->firstOrFail();

        Livewire::actingAs($manager)
            ->test('pages::roles.form')
            ->set('roleName', 'Operations Viewer')
            ->set('selectedPermissionIds', [(string) $permission->id])
            ->call('createRole')
            ->assertHasNoErrors();

        $role = Role::query()
            ->where('branch_id', $branch->id)
            ->where('name', 'Operations Viewer')
            ->firstOrFail();

        $this->assertTrue($role->hasPermissionTo('settings.view'));
        $this->assertFalse($role->hasPermissionTo('settings.manage'));
    }

    public function test_settings_page_shows_and_updates_only_active_branch_settings(): void
    {
        $branch = Branch::factory()->create(['code' => 'MAIN']);
        $manager = User::factory()->create();
        $this->makeBranchAdministrator($manager, $branch);
        $setting = $branch->settings()->create([
            'key' => 'check_in',
            'value' => ['time' => '14:00'],
        ]);

        $otherBranch = Branch::factory()->create(['code' => 'NORTH']);
        $otherSetting = $otherBranch->settings()->create([
            'key' => 'private_check_in',
            'value' => ['time' => '15:00'],
        ]);

        Livewire::actingAs($manager)
            ->test('pages::settings.index')
            ->assertSee('check_in')
            ->assertDontSee('private_check_in')
            ->assertSee('Edit value');

        Livewire::actingAs($manager)
            ->test('pages::settings.form', ['setting' => $setting])
            ->set('value', '{"time":"15:30"}')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['time' => '15:30'], $setting->fresh()->value);
        $this->assertSame(['time' => '15:00'], $otherSetting->fresh()->value);
    }

    private function makeBranchAdministrator(User $user, Branch $branch): void
    {
        app(PermissionSeeder::class)->run();
        $user->branches()->attach($branch);
        $user->switchToBranch($branch);
        setPermissionsTeamId($branch->id);

        $administratorRole = Role::create([
            'name' => 'Administrator',
            'guard_name' => 'web',
            'branch_id' => $branch->id,
        ]);
        $administratorRole->syncPermissions(Permission::query()->where('guard_name', 'web')->get());
        $user->assignRole($administratorRole);
    }
}

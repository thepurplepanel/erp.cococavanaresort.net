<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class AccountSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_settings_require_authentication(): void
    {
        $this->get(route('account'))
            ->assertRedirect(route('login'));
    }

    public function test_authenticated_user_sees_account_menu_and_settings_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('account'))
            ->assertOk()
            ->assertSee('Account settings')
            ->assertSee('Sign out')
            ->assertSee(route('logout'));
    }

    public function test_user_can_update_their_profile_details(): void
    {
        $user = User::factory()->create([
            'name' => 'Resort Staff',
            'email' => 'staff@example.test',
        ]);

        Livewire::actingAs($user)
            ->test('pages::account.form')
            ->set('name', 'Updated Staff')
            ->set('email', 'updated@example.test')
            ->call('saveProfile')
            ->assertHasNoErrors()
            ->assertRedirect(route('account'));

        $this->assertSame('Updated Staff', $user->fresh()->name);
        $this->assertSame('updated@example.test', $user->fresh()->email);
    }

    public function test_user_can_change_password_with_their_current_password(): void
    {
        $user = User::factory()->create(['password' => 'current-password-123']);

        Livewire::actingAs($user)
            ->test('pages::account.form')
            ->set('currentPassword', 'current-password-123')
            ->set('newPassword', 'new-password-123')
            ->set('newPassword_confirmation', 'new-password-123')
            ->call('changePassword')
            ->assertHasNoErrors()
            ->assertSet('currentPassword', '')
            ->assertSet('newPassword', '')
            ->assertSet('newPassword_confirmation', '');

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
    }

    public function test_wrong_current_password_does_not_change_the_password(): void
    {
        $user = User::factory()->create(['password' => 'current-password-123']);

        Livewire::actingAs($user)
            ->test('pages::account.form')
            ->set('currentPassword', 'wrong-password-123')
            ->set('newPassword', 'new-password-123')
            ->set('newPassword_confirmation', 'new-password-123')
            ->call('changePassword')
            ->assertHasErrors(['currentPassword']);

        $this->assertTrue(Hash::check('current-password-123', $user->fresh()->password));
    }
}

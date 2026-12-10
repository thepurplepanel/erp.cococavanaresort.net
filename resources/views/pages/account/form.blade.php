<?php

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $name = '';

    public string $email = '';

    public string $currentPassword = '';

    public string $newPassword = '';

    public string $newPassword_confirmation = '';

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $this->name = $user->name;
        $this->email = $user->email;
    }

    public function saveProfile(): RedirectResponse
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
        ]);

        $user->fill($validated)->save();

        session()->flash('status', 'Account details saved.');

        return redirect()->route('account');
    }

    public function changePassword(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $validated = $this->validate([
            'currentPassword' => ['required', 'current_password'],
            'newPassword' => ['required', 'string', 'min:12', 'confirmed', 'different:currentPassword'],
        ]);

        $user->password = $validated['newPassword'];
        $user->save();

        $this->reset(['currentPassword', 'newPassword', 'newPassword_confirmation']);
        session()->flash('status', 'Password updated.');
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PERSONAL ACCOUNT</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">Edit account</h2>
        <p class="text-sm leading-6 text-muted">Update your sign-in details and keep your password secure.</p>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-5" aria-labelledby="profile-details-title">
        <div class="flex flex-col gap-1">
            <h3 id="profile-details-title" class="text-lg font-semibold text-ink">Profile details</h3>
            <p class="text-sm text-muted">These details identify your account across the resort workspace.</p>
        </div>

        <form wire:submit="saveProfile" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="account-name">Full name</label>
                    <input id="account-name" class="phase1-input" type="text" wire:model="name" autocomplete="name" required>
                    @error('name') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="account-email">Email address</label>
                    <input id="account-email" class="phase1-input" type="email" wire:model="email" autocomplete="email" required>
                    @error('email') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="saveProfile">
                    <span wire:loading.remove wire:target="saveProfile">Save profile</span>
                    <span wire:loading wire:target="saveProfile">Saving…</span>
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('account') }}">Cancel</a>
            </div>
        </form>
    </section>

    <section class="phase1-card flex flex-col gap-5" aria-labelledby="password-title">
        <div class="flex flex-col gap-1">
            <h3 id="password-title" class="text-lg font-semibold text-ink">Change password</h3>
            <p class="text-sm text-muted">Confirm your current password before choosing a new one.</p>
        </div>

        <form wire:submit="changePassword" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-2 sm:col-span-2">
                    <label class="phase1-label" for="current-password">Current password</label>
                    <input id="current-password" class="phase1-input" type="password" wire:model="currentPassword" autocomplete="current-password" required>
                    @error('currentPassword') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="new-password">New password</label>
                    <input id="new-password" class="phase1-input" type="password" wire:model="newPassword" autocomplete="new-password" required>
                    @error('newPassword') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="new-password-confirmation">Confirm new password</label>
                    <input id="new-password-confirmation" class="phase1-input" type="password" wire:model="newPassword_confirmation" autocomplete="new-password" required>
                </div>
            </div>

            <p class="text-xs leading-5 text-muted">Use at least 12 characters. Your new password must differ from the current one.</p>

            <button class="phase1-button phase1-button-secondary w-fit" type="submit" wire:loading.attr="disabled" wire:target="changePassword">
                <span wire:loading.remove wire:target="changePassword">Update password</span>
                <span wire:loading wire:target="changePassword">Updating…</span>
            </button>
        </form>
    </section>
</div>

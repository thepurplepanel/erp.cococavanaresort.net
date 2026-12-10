<?php

use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public string $name = '';

    public string $email = '';

    public function mount(): void
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        $this->name = $user->name;
        $this->email = $user->email;
    }
};
?>

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div class="flex flex-col gap-2">
            <p class="text-xs font-semibold tracking-[0.16em] text-brand">PERSONAL ACCOUNT</p>
            <h2 class="text-2xl font-semibold tracking-tight text-ink">Account settings</h2>
            <p class="text-sm leading-6 text-muted">Manage the personal details and sign-in security for your account.</p>
        </div>
        <a class="phase1-button phase1-button-primary w-fit" href="{{ route('account.edit') }}">Edit account</a>
    </section>

    @if (session('status'))
        <div role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3 text-sm font-medium text-ink">{{ session('status') }}</div>
    @endif

    <section class="phase1-card flex flex-col gap-4">
        <div class="flex flex-col gap-1">
            <span class="text-xs font-semibold tracking-wide text-muted">FULL NAME</span>
            <p class="font-medium text-ink">{{ $name }}</p>
        </div>
        <div class="flex flex-col gap-1">
            <span class="text-xs font-semibold tracking-wide text-muted">EMAIL ADDRESS</span>
            <p class="font-medium text-ink">{{ $email }}</p>
        </div>
    </section>
</div>

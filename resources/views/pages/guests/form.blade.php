<?php

use App\Models\Branch;
use App\Models\Guest;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Guest profile')] class extends Component
{
    public ?int $guestId = null;

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $phone = '';

    public string $nationality = '';

    public string $idType = '';

    public string $idNumber = '';

    public string $birthDate = '';

    public string $address = '';

    public string $notes = '';

    public function mount(?Guest $guest = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);

        if ($guest === null) {
            return;
        }

        $guest = Guest::query()
            ->where('organization_id', $branch->organization_id)
            ->whereKey($guest->getKey())
            ->firstOrFail();

        $this->guestId = $guest->id;
        $this->firstName = $guest->first_name;
        $this->lastName = $guest->last_name;
        $this->email = $guest->email ?? '';
        $this->phone = $guest->phone ?? '';
        $this->nationality = $guest->nationality ?? '';
        $this->idType = $guest->id_type ?? '';
        $this->idNumber = $guest->id_number ?? '';
        $this->birthDate = $guest->birth_date?->toDateString() ?? '';
        $this->address = $guest->address ?? '';
        $this->notes = $guest->notes ?? '';
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $validated = $this->validate([
            'firstName' => ['required', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'idType' => ['nullable', 'string', 'max:100'],
            'idNumber' => ['nullable', 'string', 'max:100'],
            'birthDate' => ['nullable', 'date', 'before_or_equal:today'],
            'address' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $attributes = [
            'first_name' => $validated['firstName'],
            'last_name' => $validated['lastName'],
            'email' => $validated['email'] ?: null,
            'phone' => $validated['phone'] ?: null,
            'nationality' => $validated['nationality'] ?: null,
            'id_type' => $validated['idType'] ?: null,
            'id_number' => $validated['idNumber'] ?: null,
            'birth_date' => $validated['birthDate'] ?: null,
            'address' => $validated['address'] ?: null,
            'notes' => $validated['notes'] ?: null,
        ];

        if ($this->guestId === null) {
            $branch->organization->guests()->create($attributes);
            session()->flash('status', 'Guest added.');
        } else {
            $guest = Guest::query()
                ->where('organization_id', $branch->organization_id)
                ->whereKey($this->guestId)
                ->firstOrFail();
            $guest->update($attributes);
            session()->flash('status', 'Guest updated.');
        }

        $this->redirect(route('guests'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('guests.manage'), 403);

        return $user;
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 3 · GUESTS</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $guestId === null ? 'Add guest' : 'Edit guest' }}</h2>
        <p class="text-sm leading-6 text-muted">Guest records are organization-wide and available to every assigned branch.</p>
    </section>

    <form class="phase1-card flex flex-col gap-5" wire:submit="save">
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2">
                <label for="guest-first-name" class="text-sm font-medium text-ink">First name</label>
                <input id="guest-first-name" class="phase1-input" type="text" wire:model="firstName" required autocomplete="given-name">
                @error('firstName') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-last-name" class="text-sm font-medium text-ink">Last name</label>
                <input id="guest-last-name" class="phase1-input" type="text" wire:model="lastName" required autocomplete="family-name">
                @error('lastName') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-email" class="text-sm font-medium text-ink">Email</label>
                <input id="guest-email" class="phase1-input" type="email" wire:model="email" autocomplete="email">
                @error('email') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-phone" class="text-sm font-medium text-ink">Phone</label>
                <input id="guest-phone" class="phase1-input" type="tel" wire:model="phone" autocomplete="tel">
                @error('phone') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-nationality" class="text-sm font-medium text-ink">Nationality</label>
                <input id="guest-nationality" class="phase1-input" type="text" wire:model="nationality">
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-birth-date" class="text-sm font-medium text-ink">Birth date</label>
                <input id="guest-birth-date" class="phase1-input" type="date" wire:model="birthDate">
                @error('birthDate') <p class="text-sm text-danger">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-id-type" class="text-sm font-medium text-ink">ID type</label>
                <input id="guest-id-type" class="phase1-input" type="text" wire:model="idType">
            </div>
            <div class="flex flex-col gap-2">
                <label for="guest-id-number" class="text-sm font-medium text-ink">ID number</label>
                <input id="guest-id-number" class="phase1-input" type="text" wire:model="idNumber">
            </div>
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label for="guest-address" class="text-sm font-medium text-ink">Address</label>
                <textarea id="guest-address" class="phase1-input min-h-20" wire:model="address" autocomplete="street-address"></textarea>
            </div>
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label for="guest-notes" class="text-sm font-medium text-ink">Notes</label>
                <textarea id="guest-notes" class="phase1-input min-h-20" wire:model="notes"></textarea>
            </div>
        </div>
        <div class="flex flex-wrap justify-end gap-3 border-t border-border pt-4">
            <a class="phase1-button phase1-button-secondary" href="{{ route('guests') }}">Cancel</a>
            <button class="phase1-button phase1-button-primary" type="submit">Save guest</button>
        </div>
    </form>
</div>

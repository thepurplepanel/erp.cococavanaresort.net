<?php

use App\Models\Amenity;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public ?int $amenityId = null;

    public string $amenityName = '';

    public string $amenityIcon = '';

    public function mount(?Amenity $amenity = null): void
    {
        $user = $this->authorizedUser();

        if ($amenity === null) {
            return;
        }

        $amenity = $this->currentBranch($user)->amenities()->whereKey($amenity->getKey())->firstOrFail();
        $this->amenityId = $amenity->id;
        $this->amenityName = $amenity->name;
        $this->amenityIcon = $amenity->icon ?? '';
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $amenity = $this->amenityId === null
            ? null
            : $branch->amenities()->whereKey($this->amenityId)->firstOrFail();
        $nameRule = Rule::unique('amenities', 'name')->where('branch_id', $branch->id);

        if ($amenity !== null) {
            $nameRule->ignore($amenity->id);
        }

        $validated = $this->validate([
            'amenityName' => ['required', 'string', 'max:255', $nameRule],
            'amenityIcon' => ['nullable', 'string', 'max:100'],
        ]);
        $attributes = [
            'name' => $validated['amenityName'],
            'icon' => $validated['amenityIcon'] ?: null,
        ];

        if ($amenity === null) {
            $branch->amenities()->create($attributes);
        } else {
            $amenity->update($attributes);
        }

        session()->flash('status', $amenity === null ? 'Amenity created.' : 'Amenity updated.');
        $this->redirect(route('rooms.amenities'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rooms.manage'), 403);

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

<div class="mx-auto flex w-full max-w-3xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $amenityId ? 'Edit amenity' : 'Add amenity' }}</h2>
        <p class="text-sm leading-6 text-muted">Maintain this branch’s amenity list for room assignments.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:items-end">
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="amenity-name">Amenity name</label>
                <input id="amenity-name" class="phase1-input" type="text" wire:model="amenityName" required>
                @error('amenityName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="amenity-icon">Icon key (optional)</label>
                <input id="amenity-icon" class="phase1-input" type="text" wire:model="amenityIcon" placeholder="wifi">
                @error('amenityIcon') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $amenityId ? 'Save amenity' : 'Add amenity' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rooms.amenities') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>

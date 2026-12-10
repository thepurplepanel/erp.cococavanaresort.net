<?php

use App\Models\Branch;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public ?int $roomTypeId = null;

    public string $roomTypeName = '';

    public string $roomTypeCode = '';

    public string $roomTypeDescription = '';

    public int $roomTypeSortOrder = 0;

    public function mount(?RoomType $roomType = null): void
    {
        $user = $this->authorizedUser();

        if ($roomType === null) {
            return;
        }

        $roomType = $this->currentBranch($user)->roomTypes()->whereKey($roomType->getKey())->firstOrFail();
        $this->roomTypeId = $roomType->id;
        $this->roomTypeName = $roomType->name;
        $this->roomTypeCode = $roomType->code;
        $this->roomTypeDescription = $roomType->description ?? '';
        $this->roomTypeSortOrder = $roomType->sort_order;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $roomType = $this->roomTypeId === null
            ? null
            : $branch->roomTypes()->whereKey($this->roomTypeId)->firstOrFail();
        $this->roomTypeCode = Str::upper(trim($this->roomTypeCode));
        $codeRule = Rule::unique('room_types', 'code')->where('branch_id', $branch->id);

        if ($roomType !== null) {
            $codeRule->ignore($roomType->id);
        }

        $validated = $this->validate([
            'roomTypeName' => ['required', 'string', 'max:255'],
            'roomTypeCode' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', $codeRule],
            'roomTypeDescription' => ['nullable', 'string', 'max:2000'],
            'roomTypeSortOrder' => ['required', 'integer', 'min:0', 'max:65535'],
        ]);
        $attributes = [
            'name' => $validated['roomTypeName'],
            'code' => $validated['roomTypeCode'],
            'description' => $validated['roomTypeDescription'] ?: null,
            'sort_order' => $validated['roomTypeSortOrder'],
        ];

        if ($roomType === null) {
            $branch->roomTypes()->create($attributes + ['is_active' => true]);
        } else {
            $roomType->update($attributes);
        }

        session()->flash('status', $roomType === null ? 'Room category created.' : 'Room category updated.');
        $this->redirect(route('rooms.categories'));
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
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $roomTypeId ? 'Edit room category' : 'Add room category' }}</h2>
        <p class="text-sm leading-6 text-muted">Categories are optional and group rooms for rates and reports.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="room-type-name">Category name</label>
                <input id="room-type-name" class="phase1-input" type="text" wire:model="roomTypeName" required>
                @error('roomTypeName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="room-type-code">Code</label>
                <input id="room-type-code" class="phase1-input uppercase" type="text" wire:model="roomTypeCode" placeholder="VILLA" required>
                @error('roomTypeCode') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label class="phase1-label" for="room-type-description">Description</label>
                <textarea id="room-type-description" class="phase1-input min-h-20" wire:model="roomTypeDescription"></textarea>
                @error('roomTypeDescription') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="room-type-sort-order">Sort order</label>
                <input id="room-type-sort-order" class="phase1-input" type="number" min="0" wire:model="roomTypeSortOrder" required>
                @error('roomTypeSortOrder') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $roomTypeId ? 'Save category' : 'Add category' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rooms.categories') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>

<?php

use App\Models\Amenity;
use App\Models\Branch;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

new class extends Component
{
    public ?int $roomId = null;

    public string $roomTypeId = '';

    public string $roomName = '';

    public string $roomNumber = '';

    public string $floor = '';

    public string $building = '';

    public string $roomDescription = '';

    public int $maxAdults = 2;

    public int $maxChildren = 0;

    public int $maxOccupancy = 2;

    public string $baseRate = '0.00';

    public int $includedMax = 2;

    public string $extraAdultFee = '0.00';

    public string $extraChildFee = '0.00';

    public string $stayTypes = 'night';

    public string $roomStatus = 'available';

    public string $roomNotes = '';

    public bool $roomIsActive = true;

    /**
     * @var array<int, int>
     */
    public array $amenityIds = [];

    public string $currency = 'PHP';

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $roomTypes = [];

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $amenities = [];

    public function mount(?Room $room = null): void
    {
        $user = $this->authorizedUser('rooms.manage');
        $branch = $this->currentBranch($user);

        $this->currency = $branch->currency;
        $this->roomTypes = $branch->roomTypes()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (RoomType $roomType): array => [
                'id' => $roomType->id,
                'name' => $roomType->name,
            ])
            ->all();
        $this->amenities = $branch->amenities()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Amenity $amenity): array => [
                'id' => $amenity->id,
                'name' => $amenity->name,
            ])
            ->all();

        if ($room === null) {
            return;
        }

        $room = $branch->rooms()->whereKey($room->getKey())->firstOrFail();
        $this->roomId = $room->id;
        $this->roomTypeId = $room->room_type_id === null ? '' : (string) $room->room_type_id;
        $this->roomName = $room->name;
        $this->roomNumber = $room->number;
        $this->floor = $room->floor ?? '';
        $this->building = $room->building ?? '';
        $this->roomDescription = $room->description ?? '';
        $this->maxAdults = $room->max_adults;
        $this->maxChildren = $room->max_children;
        $this->maxOccupancy = $room->max_occupancy;
        $this->baseRate = MoneyAmount::fromMinorUnits($room->base_rate);
        $this->includedMax = $room->included_max;
        $this->extraAdultFee = MoneyAmount::fromMinorUnits($room->extra_adult_fee);
        $this->extraChildFee = MoneyAmount::fromMinorUnits($room->extra_child_fee);
        $this->stayTypes = $room->stay_types;
        $this->roomStatus = $room->status;
        $this->roomNotes = $room->notes ?? '';
        $this->roomIsActive = $room->is_active;
        $this->amenityIds = $room->amenities()->pluck('amenities.id')->map(fn ($id): int => (int) $id)->all();
    }

    public function save(): void
    {
        $user = $this->authorizedUser('rooms.manage');
        $branch = $this->currentBranch($user);
        $room = $this->roomId === null
            ? null
            : $branch->rooms()->whereKey($this->roomId)->firstOrFail();
        $validated = $this->validateRoom($branch, $room);

        if ($validated['maxOccupancy'] < $validated['maxAdults'] + $validated['maxChildren']) {
            $this->addError('maxOccupancy', 'Maximum occupancy must cover the maximum adults and children.');

            return;
        }

        if ($validated['includedMax'] > $validated['maxOccupancy']) {
            $this->addError('includedMax', 'Included occupancy cannot exceed maximum occupancy.');

            return;
        }

        $isUpdate = $room !== null;

        DB::transaction(function () use ($branch, $room, $validated): void {
            if ($room === null) {
                $room = $branch->rooms()->create($this->roomAttributes($validated));
            } else {
                $room->update($this->roomAttributes($validated));
            }

            $room->amenities()->sync(
                collect($validated['amenityIds'] ?? [])
                    ->mapWithKeys(fn (int $amenityId): array => [$amenityId => ['branch_id' => $branch->id]])
                    ->all(),
            );
        });

        session()->flash('status', $isUpdate ? 'Room updated.' : 'Room added to the inventory.');
        $this->redirect(route('rooms'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRoom(Branch $branch, ?Room $room = null): array
    {
        $roomNumberRule = Rule::unique('rooms', 'number')->where('branch_id', $branch->id);

        if ($room !== null) {
            $roomNumberRule->ignore($room->id);
        }

        return $this->validate([
            'roomTypeId' => [
                'nullable',
                'integer',
                Rule::exists('room_types', 'id')->where('branch_id', $branch->id)->whereNull('deleted_at'),
            ],
            'roomName' => ['required', 'string', 'max:255'],
            'roomNumber' => ['required', 'string', 'max:50', $roomNumberRule],
            'floor' => ['nullable', 'string', 'max:100'],
            'building' => ['nullable', 'string', 'max:255'],
            'roomDescription' => ['nullable', 'string', 'max:2000'],
            'maxAdults' => ['required', 'integer', 'min:1', 'max:255'],
            'maxChildren' => ['required', 'integer', 'min:0', 'max:255'],
            'maxOccupancy' => ['required', 'integer', 'min:1', 'max:255'],
            'baseRate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'includedMax' => ['required', 'integer', 'min:1', 'max:255'],
            'extraAdultFee' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'extraChildFee' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'stayTypes' => ['required', Rule::in(['night', 'day', 'both'])],
            'roomStatus' => ['required', Rule::in(['available', 'out_of_order', 'blocked'])],
            'roomNotes' => ['nullable', 'string', 'max:2000'],
            'roomIsActive' => ['required', 'boolean'],
            'amenityIds' => ['array'],
            'amenityIds.*' => [
                'integer',
                Rule::exists('amenities', 'id')->where('branch_id', $branch->id),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function roomAttributes(array $validated): array
    {
        return [
            'room_type_id' => $validated['roomTypeId'] ?: null,
            'name' => $validated['roomName'],
            'number' => $validated['roomNumber'],
            'floor' => $validated['floor'] ?: null,
            'building' => $validated['building'] ?: null,
            'description' => $validated['roomDescription'] ?: null,
            'max_adults' => $validated['maxAdults'],
            'max_children' => $validated['maxChildren'],
            'max_occupancy' => $validated['maxOccupancy'],
            'base_rate' => MoneyAmount::toMinorUnits($validated['baseRate']),
            'included_max' => $validated['includedMax'],
            'extra_adult_fee' => MoneyAmount::toMinorUnits($validated['extraAdultFee']),
            'extra_child_fee' => MoneyAmount::toMinorUnits($validated['extraChildFee']),
            'stay_types' => $validated['stayTypes'],
            'status' => $validated['roomStatus'],
            'is_active' => $validated['roomIsActive'],
            'notes' => $validated['roomNotes'] ?: null,
        ];
    }

    private function authorizedUser(string $permission): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can($permission), 403);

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

<div class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $roomId ? 'Edit room' : 'Add a room' }}</h2>
        <p class="max-w-3xl text-sm leading-6 text-muted">Set inventory, capacity, stay types, and amenities for this branch.</p>
    </section>

    <section class="phase1-card flex flex-col gap-5">
        <p class="text-sm text-muted">Rates and extra guest fees are entered as integer minor currency units.</p>

        <form wire:submit="save" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-name">Room name</label>
                    <input id="room-name" class="phase1-input" type="text" wire:model="roomName" required>
                    @error('roomName') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-number">Room number</label>
                    <input id="room-number" class="phase1-input" type="text" wire:model="roomNumber" required>
                    @error('roomNumber') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-type-select">Category</label>
                    <select id="room-type-select" class="phase1-input" wire:model="roomTypeId">
                        <option value="">Uncategorized</option>
                        @foreach ($roomTypes as $roomType)
                            <option value="{{ $roomType['id'] }}">{{ $roomType['name'] }}</option>
                        @endforeach
                    </select>
                    @error('roomTypeId') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="room-floor">Floor</label>
                        <input id="room-floor" class="phase1-input" type="text" wire:model="floor">
                        @error('floor') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="room-building">Building</label>
                        <input id="room-building" class="phase1-input" type="text" wire:model="building">
                        @error('building') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-max-adults">Max adults</label>
                    <input id="room-max-adults" class="phase1-input" type="number" min="1" wire:model="maxAdults" required>
                    @error('maxAdults') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-max-children">Max children</label>
                    <input id="room-max-children" class="phase1-input" type="number" min="0" wire:model="maxChildren" required>
                    @error('maxChildren') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-max-occupancy">Maximum occupancy</label>
                    <input id="room-max-occupancy" class="phase1-input" type="number" min="1" wire:model="maxOccupancy" required>
                    @error('maxOccupancy') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-included-max">Included guests</label>
                    <input id="room-included-max" class="phase1-input" type="number" min="1" wire:model="includedMax" required>
                    @error('includedMax') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-base-rate">Base rate ({{ $currency }})</label>
                    <input id="room-base-rate" class="phase1-input" type="number" min="0" step="0.01" wire:model="baseRate" required>
                    @error('baseRate') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-extra-adult-fee">Extra adult fee ({{ $currency }})</label>
                    <input id="room-extra-adult-fee" class="phase1-input" type="number" min="0" step="0.01" wire:model="extraAdultFee" required>
                    @error('extraAdultFee') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-extra-child-fee">Extra child fee ({{ $currency }})</label>
                    <input id="room-extra-child-fee" class="phase1-input" type="number" min="0" step="0.01" wire:model="extraChildFee" required>
                    @error('extraChildFee') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-stay-types">Stay types</label>
                    <select id="room-stay-types" class="phase1-input" wire:model="stayTypes" required>
                        <option value="night">Night stay</option>
                        <option value="day">Day stay</option>
                        <option value="both">Flexible (day or night)</option>
                    </select>
                    @error('stayTypes') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-status">Room status</label>
                    <select id="room-status" class="phase1-input" wire:model="roomStatus" required>
                        <option value="available">Available</option>
                        <option value="out_of_order">Out of order</option>
                        <option value="blocked">Blocked</option>
                    </select>
                    @error('roomStatus') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <label class="flex items-center gap-2 text-sm text-ink">
                <input type="checkbox" wire:model="roomIsActive">
                Active for rate setup
            </label>

            @if ($amenities)
                <fieldset class="flex flex-col gap-3">
                    <legend class="phase1-label">Amenities</legend>
                    <div class="flex flex-wrap gap-3">
                        @foreach ($amenities as $amenity)
                            <label wire:key="room-amenity-{{ $amenity['id'] }}" class="flex items-center gap-2 rounded-lg border border-border px-3 py-2 text-sm text-ink">
                                <input type="checkbox" value="{{ $amenity['id'] }}" wire:model="amenityIds">
                                {{ $amenity['name'] }}
                            </label>
                        @endforeach
                    </div>
                    @error('amenityIds') <p class="phase1-error">{{ $message }}</p> @enderror
                    @error('amenityIds.*') <p class="phase1-error">{{ $message }}</p> @enderror
                </fieldset>
            @endif

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-description">Description</label>
                    <textarea id="room-description" class="phase1-input min-h-20" wire:model="roomDescription"></textarea>
                    @error('roomDescription') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="room-notes">Internal notes</label>
                    <textarea id="room-notes" class="phase1-input min-h-20" wire:model="roomNotes"></textarea>
                    @error('roomNotes') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $roomId ? 'Save room' : 'Add room' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rooms') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>

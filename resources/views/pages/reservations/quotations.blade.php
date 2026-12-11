<?php

use App\Enums\ReservationStayType;
use App\Models\Branch;
use App\Models\Quotation;
use App\Models\User;
use App\Services\MoneyAmount;
use App\Services\ReservationBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Quotations')] class extends Component
{
    public string $guestName = '';
    public string $checkIn = '';
    public string $checkOut = '';
    public string $stayType = 'night';
    public string $search = '';

    public array $options = [
        'A' => ['promo' => '', 'rooms' => [['room_id' => '', 'rate_plan_id' => '', 'adults' => 1, 'children' => 0, 'infants' => 0]]],
        'B' => ['promo' => '', 'rooms' => []],
    ];

    #[Locked]
    public array $rooms = [];
    #[Locked]
    public array $ratePlans = [];
    #[Locked]
    public array $promotions = [];
    #[Locked]
    public array $history = [];
    #[Locked]
    public ?array $selectedQuote = null;
    #[Locked]
    public string $quoteMessage = '';
    #[Locked]
    public string $currency = '';
    #[Locked]
    public ?array $transferSuggestion = null;

    public function mount(): void
    {
        $branch = $this->branch();
        $this->checkIn = now()->toDateString();
        $this->checkOut = now()->addDay()->toDateString();
        $this->currency = $branch->currency;
        $this->rooms = $branch->rooms()->where('is_active', true)->where('status', 'available')
            ->orderBy('number')->get(['id', 'number', 'name', 'stay_types'])
            ->toArray();
        $this->ratePlans = $branch->ratePlans()->where('is_active', true)
            ->orderBy('name')->get(['id', 'name'])->toArray();
        $this->promotions = $branch->promoCodes()->where('is_active', true)
            ->orderBy('code')->get(['id', 'code'])->toArray();
        $this->loadHistory();
    }

    public function updatedStayType(): void
    {
        if ($this->stayType === 'day') {
            $this->checkOut = $this->checkIn;
        } elseif ($this->checkOut <= $this->checkIn && $this->checkIn !== ''
            && validator(['date' => $this->checkIn], ['date' => ['date_format:Y-m-d']])->passes()) {
            $this->checkOut = CarbonImmutable::parse($this->checkIn)->addDay()->toDateString();
        }
    }

    public function updatedCheckIn(): void
    {
        $this->updatedStayType();
    }

    public function updatedSearch(): void
    {
        $this->loadHistory();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['stayType', 'checkIn', 'checkOut'], true) || str_starts_with($property, 'options.')) {
            $this->transferSuggestion = null;
        }
    }

    public function suggestTransfers(): void
    {
        $branch = $this->branch();
        $this->transferSuggestion = null;
        $validated = $this->validate([
            'stayType' => ['required', Rule::in(['night'])],
            'checkIn' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'checkOut' => ['required', 'date_format:Y-m-d', 'after:checkIn'],
            'options.A.rooms' => ['required', 'array', 'size:1'],
            'options.A.rooms.0.adults' => ['required', 'integer', 'min:1', 'max:255'],
            'options.A.rooms.0.children' => ['required', 'integer', 'min:0', 'max:255'],
            'options.A.rooms.0.infants' => ['required', 'integer', 'min:0', 'max:255'],
        ]);
        $checkIn = CarbonImmutable::parse($validated['checkIn'])->startOfDay();
        $checkOut = CarbonImmutable::parse($validated['checkOut'])->startOfDay();
        if ($checkIn->diffInDays($checkOut) > 366) {
            $this->addError('checkOut', 'Transfer suggestions are limited to 366 days.');
            return;
        }
        $party = $validated['options']['A']['rooms'][0];
        $this->transferSuggestion = app(\App\Services\ReservationAvailability::class)->suggestTransfers(
            $branch, $checkIn, $checkOut, (int) $party['adults'], (int) $party['children'], (int) $party['infants'],
        );
    }

    public function addRoom(string $option): void
    {
        $this->branch();
        $this->transferSuggestion = null;
        abort_unless(in_array($option, ['A', 'B'], true), 404);
        if (count($this->options[$option]['rooms']) >= 10) {
            $this->addError('options', 'Each option can contain at most 10 rooms.');
            return;
        }
        $this->options[$option]['rooms'][] = ['room_id' => '', 'rate_plan_id' => '', 'adults' => 1, 'children' => 0, 'infants' => 0];
    }

    public function removeRoom(string $option, int $index): void
    {
        $this->branch();
        $this->transferSuggestion = null;
        abort_unless(in_array($option, ['A', 'B'], true), 404);
        if ($option === 'A' && count($this->options['A']['rooms']) <= 1) {
            $this->addError('options', 'Option A must contain at least one room.');
            return;
        }
        abort_unless(array_key_exists($index, $this->options[$option]['rooms']), 404);
        array_splice($this->options[$option]['rooms'], $index, 1);
    }

    public function saveQuotation(): void
    {
        $branch = $this->branch();
        $validated = $this->validate([
            'guestName' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'stayType' => ['required', Rule::enum(ReservationStayType::class)],
            'checkIn' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'checkOut' => ['required', 'date_format:Y-m-d', $this->stayType === 'day' ? 'same:checkIn' : 'after:checkIn'],
            'options' => ['required', 'array:A,B'],
            'options.A.rooms' => ['required', 'array', 'min:1', 'max:10'],
            'options.B.rooms' => ['present', 'array', 'max:10'],
            'options.*.promo' => ['nullable', 'integer', Rule::exists('promo_codes', 'id')->where('branch_id', $branch->id)],
            'options.*.rooms.*.room_id' => ['required', 'integer', Rule::exists('rooms', 'id')->where('branch_id', $branch->id)->whereNull('deleted_at')],
            'options.*.rooms.*.rate_plan_id' => ['required', 'integer', Rule::exists('rate_plans', 'id')->where('branch_id', $branch->id)->whereNull('deleted_at')],
            'options.*.rooms.*.adults' => ['required', 'integer', 'min:1', 'max:255'],
            'options.*.rooms.*.children' => ['required', 'integer', 'min:0', 'max:255'],
            'options.*.rooms.*.infants' => ['required', 'integer', 'min:0', 'max:255'],
        ]);
        $checkIn = CarbonImmutable::parse($validated['checkIn'])->startOfDay();
        $checkOut = CarbonImmutable::parse($validated['checkOut'])->startOfDay();
        if ($checkIn->diffInDays($checkOut) > 366) {
            $this->addError('checkOut', 'The quotation cannot exceed 366 days.');
            return;
        }
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $snapshots = [];
        foreach ($validated['options'] as $label => $option) {
            if ($option['rooms'] === []) {
                continue;
            }
            $selections = array_map(fn (array $room): array => [
                'room_id' => (int) $room['room_id'],
                'rate_plan_id' => (int) $room['rate_plan_id'],
                'stay_type' => $validated['stayType'],
                'adults' => (int) $room['adults'],
                'children' => (int) $room['children'],
                'infants' => (int) $room['infants'],
            ], $option['rooms']);
            $snapshots[$label] = app(ReservationBookingService::class)->previewQuotation(
                $branch, $selections, $checkIn, $checkOut,
                $option['promo'] === '' || $option['promo'] === null ? null : (int) $option['promo'], $user,
            );
        }
        $quotation = $branch->quotations()->create([
            'created_by' => $user->id,
            'guest_name' => trim($validated['guestName']),
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'currency' => $branch->currency,
            'options' => $snapshots,
        ]);
        $this->loadHistory();
        $this->openQuotation($quotation->id);
        session()->flash('status', 'Quotation saved. No rooms have been reserved.');
    }

    public function openQuotation(int $id): void
    {
        $quote = $this->branch()->quotations()->findOrFail($id);
        $this->selectedQuote = [
            'id' => $quote->id,
            'guest_name' => $quote->guest_name,
            'check_in' => $quote->check_in->toDateString(),
            'check_out' => $quote->check_out->toDateString(),
            'currency' => $quote->currency,
            'options' => $quote->options,
        ];
        $lines = ["Quotation for {$quote->guest_name}", "{$quote->check_in->toDateString()} to {$quote->check_out->toDateString()}"];
        foreach ($quote->options as $label => $option) {
            $lines[] = "Option {$label}:";
            foreach ($option['rooms'] as $room) {
                $lines[] = "- {$room['name']} ({$room['adults']} adults, {$room['children']} children, {$room['infants']} infants): {$quote->currency} ".MoneyAmount::fromMinorUnits($room['total']);
                if ($room['extra_amount'] > 0) {
                    $lines[] = '  Extra guest charges included: '.$quote->currency.' '.MoneyAmount::fromMinorUnits($room['extra_amount']);
                }
                foreach ($room['dates'] as $date) {
                    $lines[] = "  {$date['date']}: {$quote->currency} ".MoneyAmount::fromMinorUnits($date['amount']);
                }
            }
            if ($option['discount'] > 0) {
                $lines[] = 'Savings: '.$quote->currency.' '.MoneyAmount::fromMinorUnits($option['discount']);
            }
            $lines[] = 'Total: '.$quote->currency.' '.MoneyAmount::fromMinorUnits($option['total']);
            $lines[] = 'Suggested deposit: '.$quote->currency.' '.MoneyAmount::fromMinorUnits($option['deposit']);
        }
        $lines[] = 'Room charges only. This quotation does not reserve a room. Availability and rates are subject to confirmation.';
        $this->quoteMessage = implode("\n", $lines);
    }

    public function deleteQuotation(int $id): void
    {
        $quote = $this->branch()->quotations()->findOrFail($id);
        $quote->delete();
        if (($this->selectedQuote['id'] ?? null) === $id) {
            $this->selectedQuote = null;
            $this->quoteMessage = '';
        }
        $this->loadHistory();
        session()->flash('status', 'Quotation deleted.');
    }

    private function loadHistory(): void
    {
        $search = trim($this->search);
        $this->history = $this->branch()->quotations()
            ->when($search !== '', fn ($query) => $query->where('guest_name', 'like', '%'.$search.'%'))
            ->orderByDesc('id')->limit(100)->get(['id', 'guest_name', 'check_in', 'check_out', 'created_at'])
            ->map(fn (Quotation $quote): array => [
                'id' => $quote->id, 'guest_name' => $quote->guest_name,
                'check_in' => $quote->check_in->toDateString(), 'check_out' => $quote->check_out->toDateString(),
            ])->all();
    }

    private function branch(): Branch
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('reservations.manage'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch, 403);
        return $branch;
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section>
        <h2 class="text-2xl font-semibold text-ink">Quotations</h2>
        <p class="text-sm text-muted">Compare room charges without reserving them. Other charges are not included. Availability and rates are checked again when a booking is made.</p>
    </section>
    @if (session('status')) <p role="status" class="rounded-xl border border-brand/20 bg-brand-soft px-4 py-3">{{ session('status') }}</p> @endif
    <form class="phase1-card flex flex-col gap-5" wire:submit="saveQuotation">
        <div class="grid gap-4 sm:grid-cols-2">
            <label class="flex flex-col gap-2 text-sm font-medium">Guest name <input class="phase1-input" wire:model="guestName" required maxlength="255"></label>
            <label class="flex flex-col gap-2 text-sm font-medium">Stay type <select class="phase1-input" wire:model.live="stayType"><option value="night">Night</option><option value="day">Day</option></select></label>
            <label class="flex flex-col gap-2 text-sm font-medium">Check-in <input class="phase1-input" type="date" min="{{ now()->toDateString() }}" wire:model.live="checkIn" required></label>
            @if ($stayType === 'night')
                <label class="flex flex-col gap-2 text-sm font-medium">Check-out <input class="phase1-input" type="date" min="{{ $checkIn }}" wire:model="checkOut" required></label>
            @endif
        </div>
        @foreach (['A', 'B'] as $label)
            <section wire:key="quote-option-{{ $label }}" class="flex flex-col gap-3 rounded-xl border border-border p-4">
                <h3 class="font-semibold text-ink">Option {{ $label }}{{ $label === 'B' ? ' (optional)' : '' }}</h3>
                @foreach ($options[$label]['rooms'] as $index => $selection)
                    <div wire:key="quote-{{ $label }}-room-{{ $index }}" class="grid gap-3 sm:grid-cols-2">
                        <label class="flex flex-col gap-1 text-sm">Room <select class="phase1-input" wire:model="options.{{ $label }}.rooms.{{ $index }}.room_id"><option value="">Choose room</option>@foreach ($rooms as $room) @if ($room['stay_types'] === 'both' || $room['stay_types'] === $stayType)<option value="{{ $room['id'] }}">{{ $room['number'] }} - {{ $room['name'] }}</option>@endif @endforeach</select></label>
                        <label class="flex flex-col gap-1 text-sm">Rate plan <select class="phase1-input" wire:model="options.{{ $label }}.rooms.{{ $index }}.rate_plan_id"><option value="">Choose rate plan</option>@foreach ($ratePlans as $ratePlan)<option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }}</option>@endforeach</select></label>
                        @foreach (['adults' => 1, 'children' => 0, 'infants' => 0] as $field => $minimum)
                            <label class="flex flex-col gap-1 text-sm">{{ ucfirst($field) }} <input class="phase1-input" type="number" min="{{ $minimum }}" max="255" wire:model="options.{{ $label }}.rooms.{{ $index }}.{{ $field }}"></label>
                        @endforeach
                        @if ($label === 'B' || count($options[$label]['rooms']) > 1)
                            <button type="button" class="phase1-button phase1-button-secondary w-fit" wire:click="removeRoom('{{ $label }}', {{ $index }})">Remove room</button>
                        @endif
                    </div>
                @endforeach
                <button type="button" class="phase1-button phase1-button-secondary w-fit" wire:click="addRoom('{{ $label }}')">Add room to option {{ $label }}</button>
                @if (count($options[$label]['rooms']))
                    <label class="flex flex-col gap-1 text-sm">Promotion <select class="phase1-input" wire:model="options.{{ $label }}.promo"><option value="">No promotion</option>@foreach ($promotions as $promotion)<option value="{{ $promotion['id'] }}">{{ $promotion['code'] }}</option>@endforeach</select></label>
                @endif
            </section>
        @endforeach
        @if ($stayType === 'night')
            <div class="flex flex-col gap-2 rounded-xl border border-border p-4">
                <h3 class="font-semibold">Room-transfer suggestion</h3>
                <p class="text-sm text-muted">Search for a single-room stay for the guest counts in option A, using up to three transfers. This does not check rate restrictions or reserve rooms.</p>
                <button class="phase1-button phase1-button-secondary w-fit" type="button" wire:click="suggestTransfers" wire:loading.attr="disabled">Suggest room transfers</button>
                @if ($transferSuggestion !== null)
                    @forelse ($transferSuggestion as $segment)
                        <p wire:key="transfer-{{ $loop->index }}" class="text-sm">{{ $segment['room'] }}: {{ $segment['check_in'] }} to {{ $segment['check_out'] }}</p>
                    @empty
                        <p class="text-sm text-muted">No matching room sequence found with up to three transfers.</p>
                    @endforelse
                    <p class="text-sm text-muted">Confirm rates, restrictions and availability for each segment before booking. Split stays require separate reservations.</p>
                @endif
            </div>
        @endif
        @if ($errors->any()) <div role="alert" class="text-sm text-danger"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
        <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">Calculate and save quotation</button>
        <span wire:loading wire:target="saveQuotation" class="text-sm text-muted">Calculating...</span>
    </form>

    @if ($selectedQuote)
        <section class="phase1-card flex flex-col gap-4" aria-labelledby="selected-quotation">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h3 id="selected-quotation" class="text-lg font-semibold">Quotation #{{ $selectedQuote['id'] }} - {{ $selectedQuote['guest_name'] }}</h3>
                <a class="phase1-button phase1-button-secondary" href="{{ route('reservations.quotations.print', $selectedQuote['id']) }}" target="_blank" rel="noopener">Print / save PDF</a>
            </div>
            <p class="text-sm text-muted">Saved rates are a snapshot. This is not a reservation.</p>
            @foreach ($selectedQuote['options'] as $label => $option)
                <div wire:key="saved-option-{{ $label }}" class="rounded-xl border border-border p-4">
                    <h4 class="font-semibold">Option {{ $label }}</h4>
                    @foreach ($option['rooms'] as $room)
                        <p>{{ $room['name'] }} - {{ $room['rate_plan'] }}: {{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($room['total']) }}</p>
                        @if ($room['extra_amount'] > 0) <p class="text-sm text-muted">Extra guest charges included before discounts: {{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($room['extra_amount']) }}</p> @endif
                        @foreach ($room['dates'] as $date)
                            <p class="text-sm text-muted">{{ $date['date'] }}:
                                @if (($date['original'] ?? $date['amount']) > $date['amount'])
                                    <s>{{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($date['original']) }}</s>
                                @endif
                                {{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($date['amount']) }}
                            </p>
                        @endforeach
                    @endforeach
                    @if ($option['discount'] > 0) <p class="text-sm">Savings: {{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($option['discount']) }}</p> @endif
                    <p class="font-semibold">Total: {{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($option['total']) }} | Suggested deposit: {{ $selectedQuote['currency'] }} {{ MoneyAmount::fromMinorUnits($option['deposit']) }}</p>
                </div>
            @endforeach
            <label class="flex flex-col gap-2 text-sm">Guest message <textarea class="phase1-input min-h-20" readonly rows="8">{{ $quoteMessage }}</textarea></label>
            <div x-data="{ status: '' }">
                <button type="button" class="phase1-button phase1-button-secondary" x-on:click="navigator.clipboard ? navigator.clipboard.writeText(@js($quoteMessage)).then(() => status = 'Copied.').catch(() => status = 'Copy failed. Select and copy the message above.') : status = 'Copy unavailable. Select and copy the message above.'">Copy message</button>
                <span role="status" x-text="status" class="text-sm"></span>
            </div>
        </section>
    @endif

    <section class="phase1-card flex flex-col gap-3">
        <h3 class="text-lg font-semibold">Quotation history</h3>
        <label class="flex flex-col gap-2 text-sm">Search guest <input class="phase1-input" type="search" wire:model.live.debounce.250ms="search"></label>
        @forelse ($history as $item)
            <div wire:key="quote-history-{{ $item['id'] }}" class="flex flex-wrap items-center justify-between gap-2 border-b border-border py-2">
                <span>{{ $item['guest_name'] }} - {{ $item['check_in'] }} to {{ $item['check_out'] }}</span>
                <div class="flex gap-2">
                    <button class="phase1-button phase1-button-secondary" type="button" wire:click="openQuotation({{ $item['id'] }})">Open</button>
                    <button class="phase1-button phase1-button-secondary" type="button" wire:click="deleteQuotation({{ $item['id'] }})" wire:confirm="Delete this quotation?">Delete</button>
                </div>
            </div>
        @empty
            <p class="text-sm text-muted">No quotations found.</p>
        @endforelse
    </section>
</div>

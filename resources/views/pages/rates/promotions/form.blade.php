<?php

use App\Models\Branch;
use App\Models\PromoCode;
use App\Models\RatePlan;
use App\Models\User;
use App\Services\MoneyAmount;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $promoCodeId = null;

    public string $promoRatePlanId = '';

    public string $promoCode = '';

    public string $discountType = 'percent';

    public string $applicationScope = 'whole_stay';

    public string $discountValue = '10';

    public string $currency = 'PHP';

    public string $validFrom = '';

    public string $validTo = '';

    public string $bookBy = '';

    public string $usageLimit = '';

    public bool $isActive = true;

    /**
     * @var array<int, array{id: int, name: string, code: string}>
     */
    public array $ratePlans = [];

    public function mount(?PromoCode $promoCode = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $this->currency = $branch->currency;
        $this->ratePlans = $branch->ratePlans()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn (RatePlan $ratePlan): array => [
                'id' => $ratePlan->id,
                'name' => $ratePlan->name,
                'code' => $ratePlan->code,
            ])
            ->all();
        $this->validFrom = now()->toDateString();
        $this->validTo = now()->addMonth()->toDateString();

        if ($promoCode === null) {
            return;
        }

        $promoCode = $branch->promoCodes()->whereKey($promoCode->getKey())->firstOrFail();
        $this->promoCodeId = $promoCode->id;
        $this->promoRatePlanId = (string) $promoCode->rate_plan_id;
        $this->promoCode = $promoCode->code;
        $this->discountType = $promoCode->discount_type;
        $this->applicationScope = $promoCode->application_scope;
        $this->discountValue = $promoCode->discount_type === 'fixed'
            ? MoneyAmount::fromMinorUnits($promoCode->discount_value)
            : (string) $promoCode->discount_value;
        $this->validFrom = $promoCode->valid_from->toDateString();
        $this->validTo = $promoCode->valid_to->toDateString();
        $this->bookBy = $promoCode->book_by?->toDateString() ?? '';
        $this->usageLimit = (string) ($promoCode->usage_limit ?? '');
        $this->isActive = $promoCode->is_active;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $promoCode = $this->promoCodeId === null
            ? null
            : $branch->promoCodes()->whereKey($this->promoCodeId)->firstOrFail();
        $this->promoCode = Str::upper(trim($this->promoCode));
        $codeRule = Rule::unique('promo_codes', 'code')->where('branch_id', $branch->id);

        if ($promoCode !== null) {
            $codeRule->ignore($promoCode->id);
        }

        $discountValueRules = $this->discountType === 'fixed'
            ? ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99']
            : ['required', 'integer', 'min:1', 'max:999999999999'];

        $validated = $this->validate([
            'promoRatePlanId' => [
                'required',
                'integer',
                Rule::exists('rate_plans', 'id')
                    ->where('branch_id', $branch->id)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'promoCode' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', $codeRule],
            'discountType' => ['required', Rule::in(['percent', 'fixed'])],
            'applicationScope' => ['required', Rule::in(['whole_stay', 'matching_nights'])],
            'discountValue' => $discountValueRules,
            'validFrom' => ['required', 'date'],
            'validTo' => ['required', 'date', 'after_or_equal:validFrom'],
            'bookBy' => ['nullable', 'date'],
            'usageLimit' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'isActive' => ['required', 'boolean'],
        ]);

        if ($validated['discountType'] === 'percent' && (int) $validated['discountValue'] > 100) {
            $this->addError('discountValue', 'Percentage discounts cannot exceed 100.');

            return;
        }

        $attributes = [
            'rate_plan_id' => $validated['promoRatePlanId'],
            'code' => $validated['promoCode'],
            'discount_type' => $validated['discountType'],
            'application_scope' => $validated['applicationScope'],
            'discount_value' => $validated['discountType'] === 'fixed'
                ? MoneyAmount::toMinorUnits($validated['discountValue'])
                : (int) $validated['discountValue'],
            'valid_from' => $validated['validFrom'],
            'valid_to' => $validated['validTo'],
            'book_by' => $validated['bookBy'] ?: null,
            'usage_limit' => $validated['usageLimit'] ?: null,
            'is_active' => $validated['isActive'],
        ];

        if ($promoCode === null) {
            $branch->promoCodes()->create($attributes + ['used_count' => 0]);
        } else {
            $promoCode->update($attributes);
        }

        session()->flash('status', $promoCode === null ? 'Promotion code created.' : 'Promotion code updated.');
        $this->redirect(route('rates.promotions'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('rates.manage'), 403);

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
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $promoCodeId ? 'Edit promotion' : 'Add promotion' }}</h2>
        <p class="text-sm leading-6 text-muted">Configure the plan, discount, active period, and optional usage limit.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label class="phase1-label" for="promo-rate-plan">Rate plan</label>
                <select id="promo-rate-plan" class="phase1-input" wire:model="promoRatePlanId" required>
                    <option value="">Choose a plan</option>
                    @foreach ($ratePlans as $ratePlan)
                        <option value="{{ $ratePlan['id'] }}">{{ $ratePlan['name'] }} · {{ $ratePlan['code'] }}</option>
                    @endforeach
                </select>
                @error('promoRatePlanId') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="promo-code">Code</label>
                <input id="promo-code" class="phase1-input uppercase" type="text" wire:model="promoCode" required>
                @error('promoCode') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="discount-type">Discount type</label>
                <select id="discount-type" class="phase1-input" wire:model.live="discountType">
                    <option value="percent">Percent</option>
                    <option value="fixed">Fixed amount ({{ $currency }})</option>
                </select>
                @error('discountType') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="discount-value">
                    {{ $discountType === 'fixed' ? 'Discount amount ('.$currency.')' : 'Discount percentage' }}
                </label>
                <input id="discount-value" class="phase1-input" type="number" min="{{ $discountType === 'fixed' ? '0.01' : '1' }}" step="{{ $discountType === 'fixed' ? '0.01' : '1' }}" wire:model="discountValue" required>
                @error('discountValue') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="promo-scope">Discount applies to</label>
                <select id="promo-scope" class="phase1-input" wire:model="applicationScope">
                    <option value="whole_stay">Whole reservation (existing behavior)</option>
                    <option value="matching_nights">Only stay dates within the valid period</option>
                </select>
                <p class="text-sm text-muted">For matching dates, a fixed discount applies per room per matching night or day; percentage discounts apply to each matching date.</p>
                @error('applicationScope') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="usage-limit">Usage limit (optional)</label>
                <input id="usage-limit" class="phase1-input" type="number" min="1" wire:model="usageLimit">
                @error('usageLimit') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="promo-valid-from">Valid from</label>
                <input id="promo-valid-from" class="phase1-input" type="date" wire:model="validFrom" required>
                @error('validFrom') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="promo-valid-to">Valid to</label>
                <input id="promo-valid-to" class="phase1-input" type="date" wire:model="validTo" required>
                @error('validTo') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="promo-book-by">Book by (optional)</label>
                <input id="promo-book-by" class="phase1-input" type="date" wire:model="bookBy">
                @error('bookBy') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
                <input type="checkbox" wire:model="isActive">
                Active
            </label>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $promoCodeId ? 'Save promotion' : 'Add promotion' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rates.promotions') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>

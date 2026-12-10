<?php

use App\Models\Branch;
use App\Models\CancellationPolicy;
use App\Models\RatePlan;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $ratePlanId = null;

    public string $ratePlanName = '';

    public string $ratePlanCode = '';

    public string $ratePlanType = 'rack';

    public string $mealPlan = 'room_only';

    public string $cancellationPolicyId = '';

    public bool $isPublic = false;

    /**
     * @var array<int, array{id: int, name: string}>
     */
    public array $cancellationPolicies = [];

    public function mount(?RatePlan $ratePlan = null): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);

        $this->cancellationPolicies = $branch->cancellationPolicies()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (CancellationPolicy $policy): array => ['id' => $policy->id, 'name' => $policy->name])
            ->all();

        if ($ratePlan === null) {
            return;
        }

        $ratePlan = $branch->ratePlans()->whereKey($ratePlan->getKey())->firstOrFail();
        $this->ratePlanId = $ratePlan->id;
        $this->ratePlanName = $ratePlan->name;
        $this->ratePlanCode = $ratePlan->code;
        $this->ratePlanType = $ratePlan->type;
        $this->mealPlan = $ratePlan->meal_plan;
        $this->cancellationPolicyId = (string) ($ratePlan->cancellation_policy_id ?? '');
        $this->isPublic = $ratePlan->is_public;
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $branch = $this->currentBranch($user);
        $ratePlan = $this->ratePlanId === null
            ? null
            : $branch->ratePlans()->whereKey($this->ratePlanId)->firstOrFail();
        $this->ratePlanCode = Str::upper(trim($this->ratePlanCode));
        $codeRule = Rule::unique('rate_plans', 'code')->where('branch_id', $branch->id);

        if ($ratePlan !== null) {
            $codeRule->ignore($ratePlan->id);
        }

        $validated = $this->validate([
            'ratePlanName' => ['required', 'string', 'max:255'],
            'ratePlanCode' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', $codeRule],
            'ratePlanType' => ['required', Rule::in(['rack', 'promo', 'package'])],
            'mealPlan' => ['required', Rule::in(['room_only', 'breakfast', 'half_board', 'full_board', 'all_inclusive'])],
            'cancellationPolicyId' => [
                'nullable',
                'integer',
                Rule::exists('cancellation_policies', 'id')->where('branch_id', $branch->id),
            ],
            'isPublic' => ['required', 'boolean'],
        ]);
        $attributes = [
            'cancellation_policy_id' => $validated['cancellationPolicyId'] ?: null,
            'name' => $validated['ratePlanName'],
            'code' => $validated['ratePlanCode'],
            'type' => $validated['ratePlanType'],
            'meal_plan' => $validated['mealPlan'],
            'is_public' => $validated['isPublic'],
        ];

        if ($ratePlan === null) {
            $branch->ratePlans()->create($attributes + ['is_active' => true]);
        } else {
            $ratePlan->update($attributes);
        }

        session()->flash('status', $ratePlan === null ? 'Rate plan created.' : 'Rate plan updated.');
        $this->redirect(route('rates.rate-plans'));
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
        <p class="text-xs font-semibold tracking-[0.16em] text-brand">PHASE 2 · ROOMS AND RATES</p>
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $ratePlanId ? 'Edit rate plan' : 'Add rate plan' }}</h2>
        <p class="text-sm leading-6 text-muted">Set the plan’s booking type, meal option, and cancellation policy.</p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="rate-plan-name">Plan name</label>
                <input id="rate-plan-name" class="phase1-input" type="text" wire:model="ratePlanName" required>
                @error('ratePlanName') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="rate-plan-code">Code</label>
                <input id="rate-plan-code" class="phase1-input uppercase" type="text" wire:model="ratePlanCode" required>
                @error('ratePlanCode') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="rate-plan-type">Plan type</label>
                <select id="rate-plan-type" class="phase1-input" wire:model="ratePlanType">
                    <option value="rack">Rack</option>
                    <option value="promo">Promotion</option>
                    <option value="package">Package</option>
                </select>
                @error('ratePlanType') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2">
                <label class="phase1-label" for="meal-plan">Meal plan</label>
                <select id="meal-plan" class="phase1-input" wire:model="mealPlan">
                    <option value="room_only">Room only</option>
                    <option value="breakfast">Breakfast</option>
                    <option value="half_board">Half board</option>
                    <option value="full_board">Full board</option>
                    <option value="all_inclusive">All inclusive</option>
                </select>
                @error('mealPlan') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <div class="flex flex-col gap-2 sm:col-span-2">
                <label class="phase1-label" for="rate-plan-policy">Cancellation policy</label>
                <select id="rate-plan-policy" class="phase1-input" wire:model="cancellationPolicyId">
                    <option value="">No policy assigned</option>
                    @foreach ($cancellationPolicies as $policy)
                        <option value="{{ $policy['id'] }}">{{ $policy['name'] }}</option>
                    @endforeach
                </select>
                @error('cancellationPolicyId') <p class="phase1-error">{{ $message }}</p> @enderror
            </div>
            <label class="flex items-center gap-2 text-sm text-ink sm:col-span-2">
                <input type="checkbox" wire:model="isPublic">
                Publicly bookable
            </label>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $ratePlanId ? 'Save plan' : 'Add rate plan' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('rates.rate-plans') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>

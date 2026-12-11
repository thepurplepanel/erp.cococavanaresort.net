<?php

use App\Models\Branch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    public ?int $branchId = null;

    public string $branchName = '';

    public string $branchCode = '';

    public string $timezone = 'Asia/Manila';

    public string $currency = 'PHP';

    public string $branchAddress = '';

    public string $branchPhone = '';

    public string $branchEmail = '';

    public string $branchFacebookUrl = '';

    public string $branchInstagramUrl = '';

    public string $branchTiktokUrl = '';

    public string $branchMessengerUrl = '';

    public string $branchWhatsappUrl = '';

    public string $branchViberUrl = '';

    public ?TemporaryUploadedFile $branchLogo = null;

    public string $branchLogoUrl = '';

    public function mount(?Branch $branch = null): void
    {
        $user = $this->authorizedUser();

        if ($branch === null) {
            return;
        }

        $currentBranch = $this->currentBranch($user);

        abort_unless($branch->is($currentBranch), 404);

        $this->branchId = $currentBranch->id;
        $this->branchName = $currentBranch->name;
        $this->branchCode = $currentBranch->code;
        $this->timezone = $currentBranch->timezone;
        $this->currency = $currentBranch->currency;
        $this->branchAddress = $currentBranch->address ?? '';
        $this->branchPhone = $currentBranch->phone ?? '';
        $this->branchEmail = $currentBranch->email ?? '';
        $this->branchFacebookUrl = $currentBranch->facebook_url ?? '';
        $this->branchInstagramUrl = $currentBranch->instagram_url ?? '';
        $this->branchTiktokUrl = $currentBranch->tiktok_url ?? '';
        $this->branchMessengerUrl = $currentBranch->messenger_url ?? '';
        $this->branchWhatsappUrl = $currentBranch->whatsapp_url ?? '';
        $this->branchViberUrl = $currentBranch->viber_url ?? '';
        $this->branchLogoUrl = $currentBranch->logo_path === null
            ? ''
            : Storage::disk('public')->url($currentBranch->logo_path);
    }

    public function save(): void
    {
        $user = $this->authorizedUser();
        $this->currency = strtoupper($this->currency);

        if ($this->branchId !== null) {
            $validated = $this->validate([
                'branchName' => ['required', 'string', 'max:255'],
                'timezone' => ['required', 'timezone'],
                'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
                'branchAddress' => ['nullable', 'string', 'max:2000'],
                'branchPhone' => ['nullable', 'string', 'max:50'],
                'branchEmail' => ['nullable', 'email', 'max:255'],
                'branchFacebookUrl' => $this->socialUrlRules(),
                'branchInstagramUrl' => $this->socialUrlRules(),
                'branchTiktokUrl' => $this->socialUrlRules(),
                'branchMessengerUrl' => $this->socialUrlRules(),
                'branchWhatsappUrl' => $this->socialUrlRules(),
                'branchViberUrl' => $this->socialUrlRules(),
                'branchLogo' => $this->branchLogoRules(),
            ]);
            $branch = $this->currentBranch($user);
            [$previousLogoPath, $logoPath] = DB::transaction(function () use ($branch, $validated): array {
                $branch = Branch::query()->lockForUpdate()->findOrFail($branch->id);
                $book = DB::table('accounting_books')->where('branch_id', $branch->id)->lockForUpdate()->first();
                if ($book?->activated_on !== null && $validated['currency'] !== $book->currency) {
                    throw ValidationException::withMessages(['currency' => 'The currency cannot be changed after accounting activation.']);
                }
                $previousLogoPath = $branch->logo_path;
                $logoPath = $this->storeBranchLogo($branch);
                $branch->update([
                    'name' => $validated['branchName'],
                    'timezone' => $validated['timezone'],
                    'currency' => $validated['currency'],
                    'address' => $validated['branchAddress'] ?: null,
                    'phone' => $validated['branchPhone'] ?: null,
                    'email' => $validated['branchEmail'] ?: null,
                    'facebook_url' => $validated['branchFacebookUrl'] ?: null,
                    'instagram_url' => $validated['branchInstagramUrl'] ?: null,
                    'tiktok_url' => $validated['branchTiktokUrl'] ?: null,
                    'messenger_url' => $validated['branchMessengerUrl'] ?: null,
                    'whatsapp_url' => $validated['branchWhatsappUrl'] ?: null,
                    'viber_url' => $validated['branchViberUrl'] ?: null,
                    'logo_path' => $logoPath ?? $branch->logo_path,
                ]);

                return [$previousLogoPath, $logoPath];
            });

            if ($logoPath !== null && $previousLogoPath !== null && ! Storage::disk('public')->delete($previousLogoPath)) {
                report(new \RuntimeException('Unable to remove the previous branch logo.'));
            }

            session()->flash('status', 'Current branch details saved.');
            $this->redirect(route('branches'));

            return;
        }

        $this->branchCode = strtoupper(trim($this->branchCode));
        $validated = $this->validate([
            'branchName' => ['required', 'string', 'max:255'],
            'branchCode' => ['required', 'string', 'max:50', 'regex:/^[A-Z0-9-]+$/', 'unique:branches,code'],
            'timezone' => ['required', 'timezone'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'branchAddress' => ['nullable', 'string', 'max:2000'],
            'branchPhone' => ['nullable', 'string', 'max:50'],
            'branchEmail' => ['nullable', 'email', 'max:255'],
            'branchFacebookUrl' => $this->socialUrlRules(),
            'branchInstagramUrl' => $this->socialUrlRules(),
            'branchTiktokUrl' => $this->socialUrlRules(),
            'branchMessengerUrl' => $this->socialUrlRules(),
            'branchWhatsappUrl' => $this->socialUrlRules(),
            'branchViberUrl' => $this->socialUrlRules(),
            'branchLogo' => $this->branchLogoRules(),
        ]);
        $currentBranch = $this->currentBranch($user);
        $permissionIds = $user->getAllPermissions()->pluck('id')->all();

        DB::transaction(function () use ($currentBranch, $permissionIds, $user, $validated): void {
            $branch = $currentBranch->organization()->firstOrFail()->branches()->create([
                'name' => $validated['branchName'],
                'code' => $validated['branchCode'],
                'timezone' => $validated['timezone'],
                'currency' => $validated['currency'],
                'address' => $validated['branchAddress'] ?: null,
                'phone' => $validated['branchPhone'] ?: null,
                'email' => $validated['branchEmail'] ?: null,
                'facebook_url' => $validated['branchFacebookUrl'] ?: null,
                'instagram_url' => $validated['branchInstagramUrl'] ?: null,
                'tiktok_url' => $validated['branchTiktokUrl'] ?: null,
                'messenger_url' => $validated['branchMessengerUrl'] ?: null,
                'whatsapp_url' => $validated['branchWhatsappUrl'] ?: null,
                'viber_url' => $validated['branchViberUrl'] ?: null,
                'is_active' => true,
            ]);
            $branch->users()->attach($user);

            $permissionRegistrar = app(PermissionRegistrar::class);
            $previousBranchId = $permissionRegistrar->getPermissionsTeamId();
            $permissionRegistrar->setPermissionsTeamId($branch->id);

            try {
                $administratorRole = Role::create([
                    'name' => 'Administrator',
                    'guard_name' => 'web',
                    'branch_id' => $branch->id,
                ]);
                $administratorRole->syncPermissions(
                    Permission::query()->where('guard_name', 'web')->whereKey($permissionIds)->get(),
                );
                $user->assignRole($administratorRole);
            } finally {
                $permissionRegistrar->setPermissionsTeamId($previousBranchId);
            }

            $logoPath = $this->storeBranchLogo($branch);

            if ($logoPath !== null) {
                $branch->update(['logo_path' => $logoPath]);
            }
        });

        session()->flash('status', 'Branch created and administrator access assigned.');
        $this->redirect(route('branches'));
    }

    private function authorizedUser(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User && $user->can('branches.manage'), 403);

        return $user;
    }

    private function currentBranch(User $user): Branch
    {
        $branch = $user->currentBranch()->first();

        abort_unless($branch instanceof Branch, 403);

        return $branch;
    }

    /**
     * @return array<int, string>
     */
    private function branchLogoRules(): array
    {
        return [
            'nullable',
            'image',
            'mimes:jpg,jpeg,png,webp',
            'extensions:jpg,jpeg,png,webp',
            'max:2048',
            'dimensions:min_width=120,min_height=60,max_width=2400,max_height=1600',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function socialUrlRules(): array
    {
        return ['nullable', 'url:https', 'max:2048'];
    }

    private function storeBranchLogo(Branch $branch): ?string
    {
        if ($this->branchLogo === null) {
            return null;
        }

        $path = $this->branchLogo->storePublicly('branches/'.$branch->getKey().'/logos', 'public');

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages([
                'branchLogo' => 'The logo could not be saved. Please try again.',
            ]);
        }

        return $path;
    }
};
?>

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ $branchId ? 'Edit current branch' : 'Add a branch' }}</h2>
        <p class="text-sm leading-6 text-muted">
            {{ $branchId ? 'Update the contact and locale details for this branch.' : 'The current administrator will be assigned to the new location with the same branch permissions.' }}
        </p>
    </section>

    <section class="phase1-card">
        <form wire:submit="save" class="flex flex-col gap-5">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-name">Branch name</label>
                    <input id="branch-name" class="phase1-input" type="text" wire:model="branchName" required>
                    @error('branchName') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                @unless ($branchId)
                    <div class="flex flex-col gap-2">
                        <label class="phase1-label" for="branch-code">Branch code</label>
                        <input id="branch-code" class="phase1-input uppercase" type="text" wire:model="branchCode" required>
                        @error('branchCode') <p class="phase1-error">{{ $message }}</p> @enderror
                    </div>
                @endunless
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-timezone">Time zone</label>
                    <input id="branch-timezone" class="phase1-input" type="text" wire:model="timezone" required>
                    @error('timezone') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-currency">Currency</label>
                    <input id="branch-currency" class="phase1-input uppercase" type="text" maxlength="3" wire:model="currency" required>
                    @error('currency') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2 md:col-span-2">
                    <label class="phase1-label" for="branch-address">Address</label>
                    <textarea id="branch-address" class="phase1-input min-h-20" wire:model="branchAddress" autocomplete="street-address"></textarea>
                    @error('branchAddress') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-phone">Phone</label>
                    <input id="branch-phone" class="phase1-input" type="tel" wire:model="branchPhone" autocomplete="tel">
                    @error('branchPhone') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-2">
                    <label class="phase1-label" for="branch-email">Branch email</label>
                    <input id="branch-email" class="phase1-input" type="email" wire:model="branchEmail" autocomplete="email">
                    @error('branchEmail') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col gap-3 md:col-span-2">
                    <div class="flex flex-col gap-1">
                        <h3 class="phase1-label">Social media and messaging</h3>
                        <p class="text-sm text-muted">Add full HTTPS links. Empty fields will not appear on printed documents.</p>
                    </div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div class="flex flex-col gap-2">
                            <label class="phase1-label" for="branch-facebook-url">Facebook</label>
                            <input id="branch-facebook-url" class="phase1-input" type="url" wire:model="branchFacebookUrl" placeholder="https://facebook.com/your-resort">
                            @error('branchFacebookUrl') <p class="phase1-error">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-col gap-2">
                            <label class="phase1-label" for="branch-instagram-url">Instagram</label>
                            <input id="branch-instagram-url" class="phase1-input" type="url" wire:model="branchInstagramUrl" placeholder="https://instagram.com/your-resort">
                            @error('branchInstagramUrl') <p class="phase1-error">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-col gap-2">
                            <label class="phase1-label" for="branch-tiktok-url">TikTok</label>
                            <input id="branch-tiktok-url" class="phase1-input" type="url" wire:model="branchTiktokUrl" placeholder="https://tiktok.com/@your-resort">
                            @error('branchTiktokUrl') <p class="phase1-error">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-col gap-2">
                            <label class="phase1-label" for="branch-messenger-url">Messenger</label>
                            <input id="branch-messenger-url" class="phase1-input" type="url" wire:model="branchMessengerUrl" placeholder="https://m.me/your-resort">
                            @error('branchMessengerUrl') <p class="phase1-error">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-col gap-2">
                            <label class="phase1-label" for="branch-whatsapp-url">WhatsApp</label>
                            <input id="branch-whatsapp-url" class="phase1-input" type="url" wire:model="branchWhatsappUrl" placeholder="https://wa.me/639XXXXXXXXX">
                            @error('branchWhatsappUrl') <p class="phase1-error">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex flex-col gap-2">
                            <label class="phase1-label" for="branch-viber-url">Viber</label>
                            <input id="branch-viber-url" class="phase1-input" type="url" wire:model="branchViberUrl" placeholder="https://invite.viber.com/...">
                            @error('branchViberUrl') <p class="phase1-error">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>
                <div class="flex flex-col gap-3 md:col-span-2">
                    <div class="flex flex-col gap-1">
                        <label class="phase1-label" for="branch-logo">Branch logo</label>
                        <p class="text-sm text-muted">PNG, JPG, or WebP; up to 2 MB. Use an image at least 120 × 60 pixels.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-4">
                        @if ($branchLogo && str_starts_with((string) $branchLogo->getMimeType(), 'image/'))
                            <img class="h-20 max-w-48 rounded-lg border border-border bg-white object-contain p-2" src="{{ $branchLogo->temporaryUrl() }}" alt="New branch logo preview">
                        @elseif ($branchLogoUrl !== '')
                            <img class="h-20 max-w-48 rounded-lg border border-border bg-white object-contain p-2" src="{{ $branchLogoUrl }}" alt="{{ $branchName }} logo">
                        @endif
                        <input id="branch-logo" class="phase1-input max-w-md" type="file" accept="image/png,image/jpeg,image/webp" wire:model="branchLogo">
                    </div>
                    <p wire:loading wire:target="branchLogo" class="text-sm text-muted">Uploading logo...</p>
                    @error('branchLogo') <p class="phase1-error">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $branchId ? 'Save branch' : 'Add branch' }}
                </button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('branches') }}">Cancel</a>
            </div>
        </form>
    </section>
</div>

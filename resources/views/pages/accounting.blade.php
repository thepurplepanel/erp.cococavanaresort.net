<?php

use App\Models\Branch;
use App\Models\User;
use App\Services\AccountingOperations;
use App\Services\AccountingReports;
use App\Services\AccountingSetup;
use App\Services\MoneyAmount;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.app'), Title('Accounting')] class extends Component
{
    public string $methodId = '';
    public string $mappingAccountId = '';
    public string $entryType = 'expense';
    public string $entryDate = '';
    public string $description = '';
    public string $firstAccount = '';
    public string $secondAccount = '';
    public string $amount = '';
    /** @var list<array{account_id: string, debit: string, credit: string}> */
    public array $journalLines = [
        ['account_id' => '', 'debit' => '', 'credit' => ''],
        ['account_id' => '', 'debit' => '', 'credit' => ''],
    ];
    public string $reversalNumber = '';
    public string $reviewReason = '';
    public string $reconcileAccount = '';
    public string $reconcileDate = '';
    public string $actualBalance = '';
    public string $explanation = '';
    public string $closeDate = '';
    public string $reportType = 'trial';
    public string $reportFrom = '';
    public string $reportTo = '';

    /** @var array<string, string> */
    #[Locked]
    public array $applied = [];
    #[Locked]
    public int $ledgerPage = 1;
    #[Locked]
    public string $section = 'accounts';

    public function mount(?string $section = null): void
    {
        $this->section = $section ?? match (request()->route()?->getName()) {
            'accounting.journal' => 'journal',
            'accounting.approvals' => 'approvals',
            'accounting.reconciliation' => 'reconciliation',
            'accounting.statements' => 'statements',
            'accounting.periods' => 'periods',
            default => 'accounts',
        };
        abort_unless(in_array($this->section, ['accounts', 'journal', 'approvals', 'reconciliation', 'statements', 'periods'], true), 404);
        [, $branch] = $this->context();
        $today = now($branch->timezone);
        $this->entryDate = $today->toDateString();
        $this->reconcileDate = $today->toDateString();
        $this->closeDate = $today->toDateString();
        $this->reportFrom = $today->copy()->startOfMonth()->toDateString();
        $this->reportTo = $today->toDateString();
        $this->applyReport();
    }

    public function mapMethod(): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        $this->validate(['methodId' => ['required', 'integer', 'min:1'], 'mappingAccountId' => ['required', 'integer', 'min:1']]);
        app(AccountingOperations::class)->mapPaymentMethod($branch, $user, (int) $this->methodId, (int) $this->mappingAccountId);
        session()->flash('status', 'Payment method mapped. Earlier payments retain their original account.');
    }

    public function deleteAccount(int $id): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        app(AccountingOperations::class)->deleteAccount($branch, $user, $id);
        session()->flash('status', 'Unused account deleted.');
    }

    public function setAccountActive(int $id, bool $active): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        app(AccountingOperations::class)->setAccountActive($branch, $user, $id, $active);
        session()->flash('status', $active ? 'Account reactivated.' : 'Account deactivated. Its history remains in reports.');
    }

    public function activate(): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        app(AccountingSetup::class)->activate($branch, $user);
        session()->flash('status', 'Accounting activated. Opening balances require a reviewed journal request.');
    }

    public function saveEntry(): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        $this->validate([
            'entryDate' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:255'],
        ]);
        $operations = app(AccountingOperations::class);
        if ($this->entryType === 'general') {
            $this->validate([
                'journalLines' => ['required', 'array', 'min:2', 'max:20'],
                'journalLines.*' => ['required', 'array:account_id,debit,credit'],
                'journalLines.*.account_id' => ['required', 'integer', 'min:1'],
                'journalLines.*.debit' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'max:10000000000'],
                'journalLines.*.credit' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'max:10000000000'],
            ]);
            $lines = array_map(fn (array $line): array => [
                'account_id' => (int) $line['account_id'],
                'debit' => MoneyAmount::toMinorUnits($line['debit'] ?: '0'),
                'credit' => MoneyAmount::toMinorUnits($line['credit'] ?: '0'),
            ], $this->journalLines);
            $operations->requestGeneral($branch, $user, $this->entryDate, $this->description, $lines);
            $this->reset('journalLines');
            session()->flash('status', 'Journal request submitted for review by another authorized user.');
        } else {
            $this->validate([
                'firstAccount' => ['required', 'integer', 'min:1'], 'secondAccount' => ['required', 'integer', 'min:1'],
                'amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01', 'max:10000000000'],
            ]);
            $operations->postSimple($branch, $user, $this->entryType, $this->entryDate, $this->description, (int) $this->firstAccount, (int) $this->secondAccount, MoneyAmount::toMinorUnits($this->amount));
            session()->flash('status', 'Entry posted.');
        }
        $this->reset('description', 'amount');
    }

    public function updatedEntryType(): void
    {
        $this->reset('firstAccount', 'secondAccount');
    }

    public function addJournalLine(): void
    {
        $this->context('accounting.manage');
        if (count($this->journalLines) >= 20) {
            $this->addError('journalLines', 'A journal request can contain at most 20 lines.');

            return;
        }
        $this->journalLines[] = ['account_id' => '', 'debit' => '', 'credit' => ''];
    }

    public function removeJournalLine(): void
    {
        $this->context('accounting.manage');
        if (count($this->journalLines) > 2) {
            array_pop($this->journalLines);
        }
    }

    public function requestReversal(): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        $this->validate([
            'reversalNumber' => ['required', 'integer', 'min:1'],
            'entryDate' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:255'],
        ]);
        $entryId = DB::table('journal_entries')->where('branch_id', $branch->id)->where('number', $this->reversalNumber)->value('id');
        if ($entryId === null) {
            $this->addError('reversalNumber', 'Entry number not found in this branch.');

            return;
        }
        app(AccountingOperations::class)->requestReversal($branch, $user, (int) $entryId, $this->entryDate, $this->description);
        $this->reset('reversalNumber', 'description');
        session()->flash('status', 'Reversal request submitted for review.');
    }

    public function review(int $id, bool $approve): void
    {
        [$user, $branch] = $this->context('accounting.approve');
        app(AccountingOperations::class)->review($branch, $user, $id, $approve, $this->reviewReason);
        $this->reset('reviewReason');
        session()->flash('status', $approve ? 'Request approved and posted.' : 'Request rejected.');
    }

    public function reconcile(): void
    {
        [$user, $branch] = $this->context('accounting.manage');
        $this->validate([
            'reconcileAccount' => ['required', 'integer', 'min:1'], 'reconcileDate' => ['required', 'date_format:Y-m-d'],
            'actualBalance' => ['required', 'regex:/^-?\d+(?:\.\d{1,2})?$/D', 'numeric', 'between:-10000000000,10000000000'],
            'explanation' => ['nullable', 'string', 'max:255'],
        ]);
        $negative = str_starts_with($this->actualBalance, '-');
        $actual = MoneyAmount::toMinorUnits($negative ? substr($this->actualBalance, 1) : $this->actualBalance);
        app(AccountingOperations::class)->reconcile($branch, $user, (int) $this->reconcileAccount, $this->reconcileDate, $negative ? -$actual : $actual, $this->explanation ?: null);
        $this->reset('actualBalance', 'explanation');
        session()->flash('status', 'Reconciliation saved; no adjusting entry was created.');
    }

    public function closePeriod(): void
    {
        [$user, $branch] = $this->context('accounting.close');
        app(AccountingOperations::class)->closePeriod($branch, $user, $this->closeDate);
        session()->flash('status', 'Accounting period closed.');
    }

    public function applyReport(): void
    {
        $this->context();
        $this->applied = app(AccountingReports::class)->validate(['type' => $this->reportType, 'from' => $this->reportFrom, 'to' => $this->reportTo]);
        $this->ledgerPage = 1;
    }

    public function nextLedgerPage(): void
    {
        $this->context();
        if ($this->section === 'statements' && $this->applied['type'] === 'ledger' && ($this->state['report']['has_more'] ?? false)) {
            $this->ledgerPage++;
            unset($this->state);
        }
    }

    public function previousLedgerPage(): void
    {
        $this->context();
        $this->ledgerPage = max(1, $this->ledgerPage - 1);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function state(): array
    {
        [, $branch] = $this->context();
        $book = DB::table('accounting_books')->where('branch_id', $branch->id)->first();
        $state = ['branch' => $branch, 'book' => $book];

        if ($this->section === 'accounts' || ($book?->activated_on && in_array($this->section, ['journal', 'approvals', 'reconciliation'], true))) {
            $state['accounts'] = app(AccountingReports::class)->balances($branch, now($branch->timezone)->toDateString());
        }
        if ($this->section === 'accounts') {
            $state['methods'] = DB::table('payment_methods')->where('branch_id', $branch->id)->orderBy('name')->get();
        }
        if (! $book?->activated_on) {
            return $state;
        }
        if ($this->section === 'approvals') {
            $requestQuery = DB::table('accounting_requests as r')->join('users as u', 'u.id', '=', 'r.submitted_by')
                ->leftJoin('users as reviewer', 'reviewer.id', '=', 'r.reviewed_by')
                ->leftJoin('journal_entries as e', 'e.id', '=', 'r.reverses_entry_id')
                ->where('r.branch_id', $branch->id)->orderByDesc('r.id')
                ->select(['r.*', 'u.name as submitter', 'reviewer.name as reviewer', 'e.number as original_number']);
            $requests = (clone $requestQuery)->where('r.status', 'pending')->get()
                ->concat((clone $requestQuery)->where('r.status', '!=', 'pending')->limit(20)->get());
            $originalLines = DB::table('journal_lines')->where('branch_id', $branch->id)
                ->whereIn('journal_entry_id', $requests->pluck('reverses_entry_id')->filter()->all())->orderBy('id')->get()->groupBy('journal_entry_id');
            foreach ($requests as $request) {
                $request->decoded_lines = $request->type === 'reversal'
                    ? ($originalLines->get($request->reverses_entry_id) ?? collect())->map(fn (object $line): array => [
                        'account_id' => $line->accounting_account_id, 'debit' => $line->credit, 'credit' => $line->debit,
                    ])->all()
                    : json_decode($request->lines, true, 512, JSON_THROW_ON_ERROR);
            }
            $state['requests'] = $requests;
        }
        if ($this->section === 'journal') {
            $state['entries'] = DB::table('journal_entries as e')->leftJoin('users as u', 'u.id', '=', 'e.created_by')
                ->where('e.branch_id', $branch->id)->orderByDesc('e.number')->limit(25)->get(['e.*', 'u.name as creator']);
        }
        if ($this->section === 'reconciliation') {
            $state['reconciliations'] = DB::table('accounting_reconciliations as r')->join('accounting_accounts as a', 'a.id', '=', 'r.accounting_account_id')
                ->join('users as u', 'u.id', '=', 'r.created_by')->where('r.branch_id', $branch->id)->orderByDesc('r.id')->limit(20)
                ->get(['r.*', 'a.name as account_name', 'u.name as creator']);
        }
        if ($this->section === 'statements') {
            $state['report'] = app(AccountingReports::class)->report($branch, $this->applied, $this->ledgerPage);
            $state['types'] = app(AccountingReports::class)->types();
        }
        if ($this->section === 'periods') {
            $state['events'] = DB::table('accounting_events as e')->leftJoin('users as u', 'u.id', '=', 'e.created_by')
                ->where('e.branch_id', $branch->id)->orderByDesc('e.id')->limit(20)->get(['e.*', 'u.name as creator']);
            $state['closures'] = DB::table('accounting_period_closures as c')->join('users as u', 'u.id', '=', 'c.created_by')
                ->where('c.branch_id', $branch->id)->orderByDesc('c.id')->limit(20)->get(['c.*', 'u.name as creator']);
        }

        return $state;
    }

    /** @return array{User, Branch} */
    private function context(string $permission = 'accounting.view'): array
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->can('accounting.view') && $user->can($permission), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $branch->is_active && $user->branches()->whereKey($branch->id)->exists(), 403);

        return [$user, $branch];
    }
};
?>

<div class="mx-auto flex w-full max-w-7xl flex-col gap-6">
    <section class="flex flex-col gap-2">
        <h2 class="text-2xl font-semibold tracking-tight text-ink">{{ match ($section) {
            'accounts' => 'Accounts and setup',
            'journal' => 'Journal entries',
            'approvals' => 'Journal approvals',
            'reconciliation' => 'Reconciliation',
            'statements' => 'Financial statements',
            'periods' => 'Periods and activity',
        } }}</h2>
        <p class="text-sm text-muted">Accounting · {{ $this->state['branch']->name }} · {{ $this->state['branch']->currency }}. Separate from operational reports; entries are in minor currency units internally.</p>
        @if (session('status')) <p role="status" class="text-sm text-ink">{{ session('status') }}</p> @endif
        @if ($errors->any()) <div role="alert" class="text-sm text-danger">{{ $errors->first() }}</div> @endif
    </section>

    @if ($section === 'accounts')
    <section class="phase1-card flex flex-col gap-3">
        <h3 class="text-lg font-semibold">Setup and financial accounts</h3>
        @if ($this->state['book']?->activated_on)
            <p class="text-sm text-muted">Active from {{ $this->state['book']->activated_on }} · {{ $this->state['book']->currency }} · Closed through {{ $this->state['book']->closed_through ?? 'none' }}. Branch currency is locked. Folio charges and payments must be posted in date order.</p>
        @else
            <p class="text-sm text-muted">Create financial accounts and map every active payment method first. Activation starts today and refuses existing folio items or payments; it does not import or delete trial data.</p>
            @can('accounting.manage')
                <button class="phase1-button phase1-button-primary w-fit" type="button" wire:click="activate" wire:loading.attr="disabled" wire:confirm="Activate accounting for this branch? Existing billing transactions must first be cleared.">Activate accounting</button>
            @endcan
        @endif
        @can('accounting.manage')
            <a class="phase1-button phase1-button-primary w-fit" href="{{ route('accounting.accounts.create') }}">Add account</a>
            <p class="text-sm text-muted">Delete unused custom accounts. Deactivate accounts with history to keep them in reports. Built-in accounts are protected; remap linked payment methods first.</p>
        @endcan
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr><th class="p-2">Code</th><th class="p-2">Account</th><th class="p-2">Type</th><th class="p-2">Status</th><th class="p-2">Debit balance as of today</th>@can('accounting.manage')<th class="p-2">Actions</th>@endcan</tr></thead>
                <tbody>
                    @forelse ($this->state['accounts'] as $account)
                        <tr wire:key="account-{{ $account->id }}">
                            <td class="border-t border-border p-2">{{ $account->code }}</td>
                            <td class="border-t border-border p-2">{{ $account->name }}</td>
                            <td class="border-t border-border p-2">{{ $account->financial_kind ?: $account->type }}</td>
                            <td class="border-t border-border p-2">{{ $account->is_active ? 'Active' : 'Inactive' }}</td>
                            <td class="border-t border-border p-2">{{ MoneyAmount::fromMinorUnits((int) $account->debit - (int) $account->credit) }}</td>
                            @can('accounting.manage')
                                <td class="border-t border-border p-2">
                                    <div class="flex flex-wrap gap-2">
                                        <a class="phase1-button phase1-button-secondary" href="{{ route('accounting.accounts.edit', $account->id) }}" aria-label="Edit {{ $account->name }}">Edit</a>
                                        @if (! array_key_exists($account->code, AccountingSetup::SYSTEM_ACCOUNTS + AccountingSetup::DEFAULT_ACCOUNTS))
                                            <button type="button" class="phase1-button phase1-button-secondary" wire:click="setAccountActive({{ $account->id }}, {{ $account->is_active ? 'false' : 'true' }})" wire:loading.attr="disabled" wire:confirm="{{ $account->is_active ? 'Deactivate this account? It cannot be used for new transactions.' : 'Reactivate this account?' }}" aria-label="{{ $account->is_active ? 'Deactivate' : 'Reactivate' }} {{ $account->name }}">{{ $account->is_active ? 'Deactivate' : 'Reactivate' }}</button>
                                            <button type="button" class="phase1-button phase1-button-secondary" wire:click="deleteAccount({{ $account->id }})" wire:loading.attr="disabled" wire:confirm="Delete this unused account? This cannot be undone." aria-label="Delete {{ $account->name }}">Delete</button>
                                        @endif
                                    </div>
                                </td>
                            @endcan
                        </tr>
                    @empty
                        <tr><td class="p-2 text-muted" colspan="{{ auth()->user()->can('accounting.manage') ? 6 : 5 }}">No accounts yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @can('accounting.manage')
            <form wire:submit="mapMethod" class="flex flex-wrap items-end gap-3">
                <label class="text-sm">Payment method <select class="phase1-input block" wire:model="methodId" required><option value="">Select</option>@foreach ($this->state['methods'] as $method)<option value="{{ $method->id }}" wire:key="method-{{ $method->id }}">{{ $method->name }}{{ $method->is_active ? '' : ' (inactive)' }}</option>@endforeach</select></label>
                <label class="text-sm">Financial account <select class="phase1-input block" wire:model="mappingAccountId" required><option value="">Select</option>@foreach ($this->state['accounts']->where('is_active', true)->where('type', 'asset')->whereNotNull('financial_kind') as $account)<option value="{{ $account->id }}" wire:key="map-account-{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>@endforeach</select></label>
                <button class="phase1-button phase1-button-secondary" type="submit" wire:loading.attr="disabled">Map method</button>
            </form>
            <p class="text-sm text-muted">Mappings: @forelse ($this->state['methods'] as $method) {{ $method->name }} → {{ $this->state['accounts']->firstWhere('id', $method->accounting_account_id)?->name ?? 'unmapped' }}{{ $loop->last ? '' : '; ' }} @empty none @endforelse</p>
        @endcan
    </section>
    @endif

    @if ($section !== 'accounts' && ! $this->state['book']?->activated_on)
        <section class="phase1-card flex flex-col gap-3">
            <p class="text-sm text-muted">Accounting is not active for this branch. Complete setup before using this page.</p>
            <a class="phase1-button phase1-button-secondary w-fit" href="{{ route('accounting') }}">Go to accounts and setup</a>
        </section>
    @elseif ($section !== 'accounts')
        @if ($section === 'journal')
        @can('accounting.manage')
            <section class="phase1-card flex flex-col gap-3">
                <h3 class="text-lg font-semibold">New entry</h3>
                <p class="text-sm text-muted">Income: financial account then income account. Expense: financial account then expense account. Transfer: source then destination. General journals require equal debits and credits and approval by another user.</p>
                <form wire:submit="saveEntry" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <label class="text-sm">Kind <select class="phase1-input w-full" wire:model.live="entryType"><option value="income">Income</option><option value="expense">Expense</option><option value="transfer">Transfer</option><option value="general">General journal / opening balance</option></select></label>
                    <label class="text-sm">Date <input class="phase1-input w-full" type="date" wire:model="entryDate" required></label>
                    <label class="text-sm">Description <input class="phase1-input w-full" wire:model="description" maxlength="255" required></label>
                    @if ($entryType === 'general')
                        <div class="flex flex-col gap-3 sm:col-span-2 lg:col-span-3">
                            @foreach ($journalLines as $index => $line)
                                <div class="grid gap-3 sm:grid-cols-3" wire:key="journal-line-{{ $index }}">
                                    <label class="text-sm">Account <select class="phase1-input w-full" wire:model="journalLines.{{ $index }}.account_id" required><option value="">Select</option>@foreach (['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expense'] as $type => $label)<optgroup label="{{ $label }}">@foreach ($this->state['accounts']->where('is_active', true)->where('type', $type) as $account)<option value="{{ $account->id }}" wire:key="journal-{{ $index }}-account-{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>@endforeach</optgroup>@endforeach</select></label>
                                    <label class="text-sm">Debit <input class="phase1-input w-full" inputmode="decimal" wire:model="journalLines.{{ $index }}.debit"></label>
                                    <label class="text-sm">Credit <input class="phase1-input w-full" inputmode="decimal" wire:model="journalLines.{{ $index }}.credit"></label>
                                </div>
                            @endforeach
                            <div class="flex gap-2"><button type="button" class="phase1-button phase1-button-secondary" wire:click="addJournalLine">Add line</button><button type="button" class="phase1-button phase1-button-secondary" wire:click="removeJournalLine" @disabled(count($journalLines) <= 2)>Remove last line</button></div>
                        </div>
                    @else
                        @php
                            $financialAccounts = $this->state['accounts']->where('is_active', true)->where('type', 'asset')->whereNotNull('financial_kind');
                            $destinationAccounts = $entryType === 'transfer'
                                ? $financialAccounts
                                : $this->state['accounts']->where('is_active', true)->where('type', $entryType);
                        @endphp
                        <label class="text-sm">Amount <input class="phase1-input w-full" inputmode="decimal" wire:model="amount" required></label>
                        <label class="text-sm">{{ $entryType === 'transfer' ? 'Source financial account' : 'Financial account' }} <select class="phase1-input w-full" wire:model="firstAccount" wire:key="first-account-{{ $entryType }}" required><option value="">Select</option>@foreach ($financialAccounts as $account)<option value="{{ $account->id }}" wire:key="first-{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>@endforeach</select></label>
                        <label class="text-sm">{{ match ($entryType) { 'income' => 'Income account', 'expense' => 'Expense account', 'transfer' => 'Destination financial account', default => 'Account' } }} <select class="phase1-input w-full" wire:model="secondAccount" wire:key="second-account-{{ $entryType }}" required><option value="">Select</option>@foreach ($destinationAccounts as $account)<option value="{{ $account->id }}" wire:key="second-{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>@endforeach</select></label>
                    @endif
                    <button class="phase1-button phase1-button-primary w-fit" type="submit" wire:loading.attr="disabled">{{ $entryType === 'general' ? 'Request approval' : 'Post entry' }}</button>
                </form>
                <form wire:submit="requestReversal" class="flex flex-wrap items-end gap-3 border-t border-border pt-3">
                    <label class="text-sm">Entry number <input class="phase1-input block" type="number" min="1" wire:model="reversalNumber" required></label>
                    <label class="text-sm">Reversal date <input class="phase1-input block" type="date" wire:model="entryDate" required></label>
                    <label class="text-sm">Reason <input class="phase1-input block" wire:model="description" maxlength="255" required></label>
                    <button class="phase1-button phase1-button-secondary" type="submit" wire:loading.attr="disabled">Request reversal</button>
                </form>
                <p class="text-sm text-muted">Correct automatic entries in billing. Posted entries are never edited or deleted.</p>
            </section>
        @endcan
        @endif

        @if ($section === 'approvals')
        <section class="phase1-card flex flex-col gap-3">
            <h3 class="text-lg font-semibold">Journal review history</h3>
            @forelse ($this->state['requests'] as $request)
                <div class="flex flex-col gap-2 border-t border-border py-3" wire:key="request-{{ $request->id }}">
                    <p class="text-sm font-semibold">#{{ $request->id }} · {{ $request->type }} · {{ $request->status }} · {{ $request->entry_date }} · Submitted by {{ $request->submitter }}</p>
                    <p class="text-sm">{{ $request->description }} @if ($request->original_number) · Original entry #{{ $request->original_number }} @endif</p>
                    @if ($request->reviewer)<p class="text-sm text-muted">Reviewed by {{ $request->reviewer }} at {{ $request->reviewed_at }} @if ($request->review_reason) · {{ $request->review_reason }} @endif</p>@endif
                    @foreach ($request->decoded_lines as $index => $line)
                        <p class="text-sm text-muted" wire:key="request-{{ $request->id }}-line-{{ $index }}">{{ $this->state['accounts']->firstWhere('id', $line['account_id'])?->name ?? 'Account unavailable' }} · Debit {{ MoneyAmount::fromMinorUnits($line['debit']) }} · Credit {{ MoneyAmount::fromMinorUnits($line['credit']) }}</p>
                    @endforeach
                    @can('accounting.approve')
                      @if ($request->status === 'pending')
                        <div class="flex flex-wrap items-end gap-2"><label class="text-sm">Rejection reason <input class="phase1-input block" wire:model="reviewReason" maxlength="255"></label><button type="button" class="phase1-button phase1-button-primary" wire:click="review({{ $request->id }}, true)" wire:loading.attr="disabled">Approve</button><button type="button" class="phase1-button phase1-button-secondary" wire:click="review({{ $request->id }}, false)" wire:loading.attr="disabled">Reject</button></div>
                      @endif
                    @endcan
                </div>
            @empty <p class="text-sm text-muted">No journal requests.</p> @endforelse
            <p class="text-sm text-muted">A different user with approval permission must review each request.</p>
        </section>
        @endif

        @if ($section === 'reconciliation')
        <section class="phase1-card flex flex-col gap-3">
            <h3 class="text-lg font-semibold">Cash count / reconciliation</h3>
            <p class="text-sm text-muted">Compare counted cash or a statement balance with the book balance at the selected date. Differences require an explanation; reconciliation does not post an adjustment. A later backdated entry can change the current book balance.</p>
            @can('accounting.manage')
                <form wire:submit="reconcile" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <label class="text-sm">Financial account <select class="phase1-input w-full" wire:model="reconcileAccount" required><option value="">Select</option>@foreach ($this->state['accounts']->where('is_active', true)->where('type', 'asset')->whereNotNull('financial_kind') as $account)<option value="{{ $account->id }}" wire:key="reconcile-account-{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</option>@endforeach</select></label>
                    <label class="text-sm">As of <input class="phase1-input w-full" type="date" wire:model="reconcileDate" required></label>
                    <label class="text-sm">Count / statement balance <input class="phase1-input w-full" inputmode="decimal" wire:model="actualBalance" required></label>
                    <label class="text-sm">Explanation <input class="phase1-input w-full" wire:model="explanation" maxlength="255"></label>
                    <button class="phase1-button phase1-button-secondary w-fit" type="submit" wire:loading.attr="disabled">Save comparison</button>
                </form>
            @endcan
            @foreach ($this->state['reconciliations'] as $record)
                <p class="border-t border-border pt-2 text-sm" wire:key="reconciliation-{{ $record->id }}">{{ $record->as_of }} · {{ $record->account_name }} · Book {{ MoneyAmount::fromMinorUnits($record->book_balance) }} · Actual {{ MoneyAmount::fromMinorUnits($record->actual_balance) }} · Difference {{ MoneyAmount::fromMinorUnits($record->actual_balance - $record->book_balance) }} · {{ $record->creator }} @if ($record->explanation) · {{ $record->explanation }} @endif</p>
            @endforeach
        </section>
        @endif

        @if ($section === 'statements')
        <section class="phase1-card flex flex-col gap-3">
            <h3 class="text-lg font-semibold">Financial statements</h3>
            <p class="text-sm text-muted">Trial balance and balance sheet are cumulative through the selected end date. Income and ledger use the selected period. Accumulated income/loss includes all income and expense entries since activation.</p>
            <form wire:submit="applyReport" class="flex flex-wrap items-end gap-3">
                <label class="text-sm">Report <select class="phase1-input block" wire:model="reportType">@foreach ($this->state['types'] as $value => $label)<option value="{{ $value }}" wire:key="report-{{ $value }}">{{ $label }}</option>@endforeach</select></label>
                <label class="text-sm">From <input class="phase1-input block" type="date" wire:model="reportFrom" required></label>
                <label class="text-sm">To <input class="phase1-input block" type="date" wire:model="reportTo" required></label>
                <button class="phase1-button phase1-button-primary" type="submit" wire:loading.attr="disabled">Apply</button>
                <a class="phase1-button phase1-button-secondary" href="{{ route('accounting.print', array_merge($applied, ['page' => $ledgerPage])) }}">Print {{ $applied['type'] === 'ledger' ? 'this page' : '' }}</a>
                <a class="phase1-button phase1-button-secondary" href="{{ route('accounting.export', $applied) }}">Export CSV</a>
            </form>
            @foreach ($this->state['report']['notes'] as $note) <p @class(['text-sm font-semibold', 'text-danger' => str_starts_with($note, 'Out of balance:')])>{{ $note }}</p> @endforeach
            <div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr>@foreach ($this->state['report']['headers'] as $header)<th class="border-b border-border p-2">{{ $header }}</th>@endforeach</tr></thead><tbody>
                @forelse ($this->state['report']['rows'] as $index => $row)<tr wire:key="statement-row-{{ $index }}">@foreach ($row as $cell)<td class="border-b border-border p-2">{{ $cell }}</td>@endforeach</tr>@empty<tr><td class="p-2 text-muted" colspan="{{ count($this->state['report']['headers']) }}">No matching records.</td></tr>@endforelse
            </tbody></table></div>
            @if ($applied['type'] === 'ledger')
                <nav class="flex flex-wrap items-center gap-3" aria-label="Ledger pages">
                    <button type="button" class="phase1-button phase1-button-secondary" wire:click="previousLedgerPage" wire:loading.attr="disabled" @disabled($ledgerPage === 1)>Previous</button>
                    <span class="text-sm text-muted">Page {{ $ledgerPage }} · CSV includes all pages</span>
                    <button type="button" class="phase1-button phase1-button-secondary" wire:click="nextLedgerPage" wire:loading.attr="disabled" @disabled(! $this->state['report']['has_more'])>Next</button>
                </nav>
            @endif
        </section>
        @endif

        @if ($section === 'journal')
        <section class="phase1-card flex flex-col gap-3">
            <h3 class="text-lg font-semibold">Recent journal entries</h3>
            @foreach ($this->state['entries'] as $entry)
                <p class="border-t border-border pt-2 text-sm" wire:key="entry-{{ $entry->id }}">#{{ $entry->number }} · {{ $entry->entry_date }} · {{ $entry->description }} · {{ $entry->creator ?? 'System' }} @if ($entry->source_type) · {{ $entry->source_type }} #{{ $entry->source_id }} @endif</p>
            @endforeach
        </section>
        @endif
        @if ($section === 'periods')
        <section class="phase1-card flex flex-col gap-3">
            <h3 class="text-lg font-semibold">Period closing</h3>
            @can('accounting.close')
                <form wire:submit="closePeriod" class="flex flex-wrap items-end gap-3 border-t border-border pt-3">
                    <label class="text-sm">Close through <input class="phase1-input block" type="date" wire:model="closeDate" required></label>
                    <button class="phase1-button phase1-button-secondary" type="submit" wire:loading.attr="disabled" wire:confirm="Close this period? Posting on or before this date will be blocked.">Close period</button>
                </form>
            @endcan
            <p class="text-sm text-muted">Closing is forward-only. Pending requests through the closing date must be reviewed first.</p>
            @foreach ($this->state['closures'] as $closure)<p class="text-sm text-muted" wire:key="closure-{{ $closure->id }}">Closed through {{ $closure->closed_through }} by {{ $closure->creator }} at {{ $closure->created_at }}</p>@endforeach
        </section>
        <section class="phase1-card flex flex-col gap-2">
            <h3 class="text-lg font-semibold">Setup activity</h3>
            @forelse ($this->state['events'] as $event)<p class="text-sm" wire:key="account-event-{{ $event->id }}">{{ $event->created_at }} · {{ $event->creator ?? 'System' }} · {{ str_replace('_', ' ', $event->event) }} · {{ $event->details }}</p>@empty<p class="text-sm text-muted">No setup activity.</p>@endforelse
        </section>
        @endif
    @endif
</div>

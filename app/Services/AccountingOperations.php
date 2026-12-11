<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountingOperations
{
    public function __construct(private AccountingLedger $ledger, private AccountingReports $reports) {}

    public function createAccount(Branch $branch, User $actor, string $code, string $name, string $type, ?string $financialKind): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('code', 'name', 'type', 'financialKind'), [
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9-]+$/', Rule::notIn(array_keys(AccountingSetup::SYSTEM_ACCOUNTS + AccountingSetup::DEFAULT_ACCOUNTS)),
                Rule::unique('accounting_accounts', 'code')->where('branch_id', $branch->id)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'financialKind' => ['nullable', Rule::in(['cash', 'bank', 'wallet', 'clearing'])],
        ])->validate();
        if ($financialKind !== null && $type !== 'asset') {
            throw ValidationException::withMessages(['financialKind' => 'A financial account must be an asset.']);
        }
        DB::transaction(function () use ($branch, $actor, $code, $name, $type, $financialKind): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $id = DB::table('accounting_accounts')->insertGetId([
                'branch_id' => $branch->id, 'code' => $code, 'name' => $name, 'type' => $type,
                'financial_kind' => $financialKind, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($branch, $actor, 'account_created', ['account_id' => $id, 'code' => $code, 'name' => $name, 'type' => $type, 'financial_kind' => $financialKind]);
        }, attempts: 3);
    }

    public function mapPaymentMethod(Branch $branch, User $actor, int $methodId, int $accountId): void
    {
        $this->member($branch, $actor);
        DB::transaction(function () use ($branch, $actor, $methodId, $accountId): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $method = DB::table('payment_methods')->where('branch_id', $branch->id)->where('id', $methodId)->first();
            $account = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $accountId)
                ->where('type', 'asset')->where('is_active', true)->whereNotNull('financial_kind')->first();
            if ($method === null || $account === null) {
                throw ValidationException::withMessages(['mapping' => 'Select a payment method and active financial account from this branch.']);
            }
            DB::table('payment_methods')->where('id', $methodId)->update(['accounting_account_id' => $accountId, 'updated_at' => now()]);
            $this->event($branch, $actor, 'payment_method_mapped', [
                'payment_method_id' => $methodId, 'previous_account_id' => $method->accounting_account_id, 'account_id' => $accountId,
            ]);
        }, attempts: 3);
    }

    public function renameAccount(Branch $branch, User $actor, int $accountId, string $name): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('name'), ['name' => ['required', 'string', 'max:255']])->validate();
        DB::transaction(function () use ($branch, $actor, $accountId, $name): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $account = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $accountId)->first();
            if ($account === null) {
                throw ValidationException::withMessages(['account' => 'Select an account from this branch.']);
            }
            DB::table('accounting_accounts')->where('id', $accountId)->update(['name' => $name, 'updated_at' => now()]);
            $this->event($branch, $actor, 'account_renamed', ['account_id' => $accountId, 'previous_name' => $account->name, 'name' => $name]);
        }, attempts: 3);
    }

    public function deleteAccount(Branch $branch, User $actor, int $accountId): void
    {
        $this->member($branch, $actor);
        DB::transaction(function () use ($branch, $actor, $accountId): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $account = $this->customAccount($branch, $accountId);
            if ($this->hasAccountReferences($branch, $accountId)) {
                throw ValidationException::withMessages(['account' => 'This account has history or linked records and cannot be deleted. Deactivate it instead.']);
            }
            DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $accountId)->delete();
            $this->event($branch, $actor, 'account_deleted', ['account_id' => $accountId, 'code' => $account->code, 'name' => $account->name]);
        }, attempts: 3);
    }

    public function setAccountActive(Branch $branch, User $actor, int $accountId, bool $active): void
    {
        $this->member($branch, $actor);
        DB::transaction(function () use ($branch, $actor, $accountId, $active): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $account = $this->customAccount($branch, $accountId);
            if ((bool) $account->is_active === $active) {
                throw ValidationException::withMessages(['account' => 'This account is already '.($active ? 'active.' : 'inactive.')]);
            }
            if (! $active) {
                if (DB::table('payment_methods')->where('branch_id', $branch->id)->where('accounting_account_id', $accountId)->exists()) {
                    throw ValidationException::withMessages(['account' => 'Remap all linked payment methods before deactivating this account.']);
                }
                if ($this->accountInRequests($branch, $accountId, true)) {
                    throw ValidationException::withMessages(['account' => 'Review pending journal requests using this account before deactivating it.']);
                }
                if ($this->hasOpenHrReferences($branch, $accountId)) {
                    throw ValidationException::withMessages(['account' => 'This account is used by active payroll or employee advances and cannot be deactivated.']);
                }
            }
            DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $accountId)
                ->update(['is_active' => $active, 'updated_at' => now()]);
            $this->event($branch, $actor, $active ? 'account_reactivated' : 'account_deactivated', [
                'account_id' => $accountId, 'code' => $account->code, 'name' => $account->name,
            ]);
        }, attempts: 3);
    }

    private function customAccount(Branch $branch, int $accountId): object
    {
        $account = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $accountId)->lockForUpdate()->first();
        if ($account === null) {
            throw ValidationException::withMessages(['account' => 'Select an account from this branch.']);
        }
        if (array_key_exists($account->code, AccountingSetup::SYSTEM_ACCOUNTS + AccountingSetup::DEFAULT_ACCOUNTS)) {
            throw ValidationException::withMessages(['account' => 'Built-in accounts cannot be deleted or deactivated.']);
        }

        return $account;
    }

    private function hasAccountReferences(Branch $branch, int $accountId): bool
    {
        foreach (['journal_lines', 'payments', 'payment_methods', 'accounting_reconciliations'] as $table) {
            if (DB::table($table)->where('branch_id', $branch->id)->where('accounting_account_id', $accountId)->exists()) {
                return true;
            }
        }
        if ($this->accountInRequests($branch, $accountId, false)) {
            return true;
        }
        if (Schema::hasTable('hr_payroll_periods') && DB::table('hr_payroll_periods')->where('branch_id', $branch->id)
            ->where(fn ($query) => $query->where('payroll_liability_account_id', $accountId)
                ->orWhere('deduction_liability_account_id', $accountId)
                ->orWhere('service_charge_liability_account_id', $accountId))->exists()) {
            return true;
        }

        return Schema::hasTable('hr_employee_advances') && DB::table('hr_employee_advances')
            ->where('branch_id', $branch->id)->where('receivable_account_id', $accountId)->exists();
    }

    private function hasOpenHrReferences(Branch $branch, int $accountId): bool
    {
        if (Schema::hasTable('hr_payroll_periods') && DB::table('hr_payroll_periods')->where('branch_id', $branch->id)
            ->whereIn('status', ['approved', 'paid'])
            ->where(fn ($query) => $query->where('payroll_liability_account_id', $accountId)
                ->orWhere('deduction_liability_account_id', $accountId)
                ->orWhere('service_charge_liability_account_id', $accountId))->exists()) {
            return true;
        }

        return Schema::hasTable('hr_employee_advances') && DB::table('hr_employee_advances')
            ->where('branch_id', $branch->id)->where('status', 'issued')->where('receivable_account_id', $accountId)->exists();
    }

    private function accountInRequests(Branch $branch, int $accountId, bool $pendingOnly): bool
    {
        $requests = DB::table('accounting_requests')->where('branch_id', $branch->id)->where('type', 'general')
            ->when($pendingOnly, fn ($query) => $query->where('status', 'pending'))->cursor();
        foreach ($requests as $request) {
            foreach (json_decode($request->lines, true, 512, JSON_THROW_ON_ERROR) as $line) {
                if ((int) $line['account_id'] === $accountId) {
                    return true;
                }
            }
        }

        return false;
    }

    public function postSimple(Branch $branch, User $actor, string $type, string $date, string $description, int $firstId, int $secondId, int $amount): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('type', 'date', 'description', 'amount'), [
            'type' => ['required', Rule::in(['income', 'expense', 'transfer'])],
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
        ])->validate();
        if ($firstId === $secondId) {
            throw ValidationException::withMessages(['accounts' => 'Choose two different accounts.']);
        }
        DB::transaction(function () use ($branch, $actor, $type, $date, $description, $firstId, $secondId, $amount): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $first = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $firstId)->where('is_active', true)->first();
            $second = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('id', $secondId)->where('is_active', true)->first();
            if ($first === null || $first->type !== 'asset' || $first->financial_kind === null || $second === null
                || ($type === 'transfer' && ($second->type !== 'asset' || $second->financial_kind === null))
                || ($type !== 'transfer' && $second->type !== $type)) {
                throw ValidationException::withMessages(['accounts' => 'Choose a financial account and a matching income, expense, or destination financial account.']);
            }
            $firstDebit = $type === 'income';
            $lines = [
                ['account_id' => $firstId, 'debit' => $firstDebit ? $amount : 0, 'credit' => $firstDebit ? 0 : $amount],
                ['account_id' => $secondId, 'debit' => $firstDebit ? 0 : $amount, 'credit' => $firstDebit ? $amount : 0],
            ];
            $this->ledger->post($branch, $date, $description, $lines, $actor);
        }, attempts: 3);
    }

    /** @param list<array{account_id: int, debit: int, credit: int}> $lines */
    public function requestGeneral(Branch $branch, User $actor, string $date, string $description, array $lines): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('date', 'description', 'lines'), [
            'date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:20'],
            'lines.*' => ['required', 'array:account_id,debit,credit'],
            'lines.*.account_id' => ['required', 'integer', 'min:1'],
            'lines.*.debit' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'lines.*.credit' => ['required', 'integer', 'min:0', 'max:1000000000000'],
        ])->validate();
        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            if (($line['debit'] > 0) === ($line['credit'] > 0)) {
                throw ValidationException::withMessages(['lines' => 'Each line must have either a debit or a credit.']);
            }
            $debits += $line['debit'];
            $credits += $line['credit'];
        }
        $accountIds = collect($lines)->pluck('account_id')->unique()->all();
        if ($debits !== $credits || $debits === 0 || count($accountIds) < 2) {
            throw ValidationException::withMessages(['lines' => 'Use at least two accounts and make total debits equal total credits.']);
        }
        DB::transaction(function () use ($branch, $actor, $date, $description, $lines, $accountIds): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $this->assertOpen($branch, $date);
            $accounts = DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('is_active', true)->whereIn('id', $accountIds)->get();
            if ($accounts->count() !== count($accountIds)) {
                throw ValidationException::withMessages(['accounts' => 'Select active accounts from this branch.']);
            }
            if ($accounts->contains(fn (object $account): bool => in_array($account->code, ['1100', '2200'], true))) {
                throw ValidationException::withMessages(['accounts' => 'Guest receivables and deposits are controlled by billing and cannot be adjusted manually.']);
            }
            DB::table('accounting_requests')->insert([
                'branch_id' => $branch->id, 'type' => 'general', 'entry_date' => $date, 'description' => $description,
                'lines' => json_encode($lines, JSON_THROW_ON_ERROR), 'status' => 'pending', 'submitted_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    public function requestReversal(Branch $branch, User $actor, int $entryId, string $date, string $reason): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('date', 'reason'), ['date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:255']])->validate();
        DB::transaction(function () use ($branch, $actor, $entryId, $date, $reason): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $this->assertOpen($branch, $date);
            $entry = DB::table('journal_entries')->where('branch_id', $branch->id)->where('id', $entryId)->first();
            if ($entry === null || $entry->source_type !== null || $entry->reverses_entry_id !== null || $date < $entry->entry_date
                || DB::table('journal_entries')->where('branch_id', $branch->id)->where('reverses_entry_id', $entryId)->exists()) {
                throw ValidationException::withMessages(['entry' => 'This entry cannot be reversed. Correct billing entries in billing.']);
            }
            DB::table('accounting_requests')->insert([
                'branch_id' => $branch->id, 'type' => 'reversal', 'entry_date' => $date, 'description' => $reason,
                'reverses_entry_id' => $entryId, 'status' => 'pending', 'submitted_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    public function review(Branch $branch, User $actor, int $requestId, bool $approve, ?string $reason): void
    {
        $this->member($branch, $actor);
        if (! $approve && (trim((string) $reason) === '' || mb_strlen((string) $reason) > 255)) {
            throw ValidationException::withMessages(['reviewReason' => 'Provide a rejection reason of 255 characters or fewer.']);
        }
        DB::transaction(function () use ($branch, $actor, $requestId, $approve, $reason): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $request = DB::table('accounting_requests')->where('branch_id', $branch->id)->where('id', $requestId)->lockForUpdate()->first();
            if ($request === null || $request->status !== 'pending') {
                throw ValidationException::withMessages(['request' => 'This request is not pending in this branch.']);
            }
            if ((int) $request->submitted_by === (int) $actor->id) {
                throw ValidationException::withMessages(['request' => 'A different authorized user must review this request.']);
            }
            $entryId = null;
            if ($approve) {
                $entryId = $request->type === 'reversal'
                    ? $this->ledger->reverse($branch, (int) $request->reverses_entry_id, $request->entry_date, $request->description, $actor)
                    : $this->ledger->post($branch, $request->entry_date, $request->description, json_decode($request->lines, true, 512, JSON_THROW_ON_ERROR), $actor);
            }
            DB::table('accounting_requests')->where('id', $requestId)->update([
                'status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $actor->id,
                'reviewed_at' => now(), 'review_reason' => $approve ? null : $reason, 'journal_entry_id' => $entryId, 'updated_at' => now(),
            ]);
        }, attempts: 3);
    }

    public function closePeriod(Branch $branch, User $actor, string $date): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('date'), ['date' => ['required', 'date_format:Y-m-d']])->validate();
        DB::transaction(function () use ($branch, $actor, $date): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $this->assertOpen($branch, $date);
            if ($date > now($branch->timezone)->toDateString()) {
                throw ValidationException::withMessages(['date' => 'A future period cannot be closed.']);
            }
            if (DB::table('accounting_requests')->where('branch_id', $branch->id)->where('status', 'pending')->where('entry_date', '<=', $date)->exists()) {
                throw ValidationException::withMessages(['date' => 'Review pending requests before closing this period.']);
            }
            DB::table('accounting_books')->where('branch_id', $branch->id)->update(['closed_through' => $date, 'updated_at' => now()]);
            DB::table('accounting_period_closures')->insert(['branch_id' => $branch->id, 'closed_through' => $date, 'created_by' => $actor->id, 'created_at' => now()]);
        }, attempts: 3);
    }

    public function reconcile(Branch $branch, User $actor, int $accountId, string $date, int $actual, ?string $explanation): void
    {
        $this->member($branch, $actor);
        Validator::make(compact('date', 'actual', 'explanation'), [
            'date' => ['required', 'date_format:Y-m-d'], 'actual' => ['required', 'integer', 'between:-1000000000000,1000000000000'],
            'explanation' => ['nullable', 'string', 'max:255'],
        ])->validate();
        DB::transaction(function () use ($branch, $actor, $accountId, $date, $actual, $explanation): void {
            Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $book = DB::table('accounting_books')->where('branch_id', $branch->id)->first();
            if ($book === null || $book->activated_on === null || $date < $book->activated_on || $date > now($branch->timezone)->toDateString()) {
                throw ValidationException::withMessages(['date' => 'Select a date from accounting activation through today.']);
            }
            $account = $this->reports->balances($branch, $date)->firstWhere('id', $accountId);
            if ($account === null || ! $account->is_active || $account->type !== 'asset' || $account->financial_kind === null) {
                throw ValidationException::withMessages(['account' => 'Select an active financial account from this branch.']);
            }
            $bookBalance = (int) $account->debit - (int) $account->credit;
            if ($actual !== $bookBalance && trim((string) $explanation) === '') {
                throw ValidationException::withMessages(['explanation' => 'Explain the difference between the book and actual balance.']);
            }
            DB::table('accounting_reconciliations')->insert([
                'branch_id' => $branch->id, 'accounting_account_id' => $accountId, 'as_of' => $date,
                'book_balance' => $bookBalance, 'actual_balance' => $actual, 'explanation' => $explanation,
                'created_by' => $actor->id, 'created_at' => now(),
            ]);
        }, attempts: 3);
    }

    private function assertOpen(Branch $branch, string $date): void
    {
        $book = DB::table('accounting_books')->where('branch_id', $branch->id)->first();
        if ($book === null || $book->activated_on === null || $date < $book->activated_on || ($book->closed_through !== null && $date <= $book->closed_through)) {
            throw ValidationException::withMessages(['date' => 'Accounting is inactive or this date is outside an open period.']);
        }
        if ($book->currency !== $branch->currency) {
            throw ValidationException::withMessages(['currency' => 'The branch currency differs from the accounting book currency.']);
        }
    }

    private function member(Branch $branch, User $actor): void
    {
        if (! $branch->users()->whereKey($actor->id)->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }
    }

    /** @param array<string, mixed> $details */
    private function event(Branch $branch, User $actor, string $event, array $details): void
    {
        DB::table('accounting_events')->insert([
            'branch_id' => $branch->id, 'created_by' => $actor->id, 'event' => $event,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}

<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AccountingLedger
{
    /**
     * @param  list<array{account_id: int, debit: int, credit: int}>  $lines
     */
    public function post(Branch $branch, string $date, string $description, array $lines, ?User $actor, ?string $sourceType = null, ?int $sourceId = null): int
    {
        $this->assertBranchMember($branch, $actor);
        Validator::make(compact('date', 'description', 'lines', 'sourceType', 'sourceId'), [
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*' => ['required', 'array:account_id,debit,credit'],
            'lines.*.account_id' => ['required', 'integer', 'min:1'],
            'lines.*.debit' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'lines.*.credit' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'sourceType' => ['nullable', 'string', 'max:255', 'required_with:sourceId'],
            'sourceId' => ['nullable', 'integer', 'min:1', 'required_with:sourceType'],
        ])->validate();

        return DB::transaction(function () use ($branch, $date, $description, $lines, $actor, $sourceType, $sourceId): int {
            $lockedBranch = Branch::query()->lockForUpdate()->findOrFail($branch->getKey());

            return $this->write($lockedBranch, $date, $description, $lines, $actor, $lockedBranch->currency, $sourceType, $sourceId, null, false);
        }, attempts: 3);
    }

    public function reverse(Branch $branch, int $entryId, string $date, string $reason, ?User $actor): int
    {
        return $this->reverseEntry($branch, $entryId, $date, $reason, $actor, null, null);
    }

    public function reverseHrSource(Branch $branch, int $entryId, string $date, string $reason, User $actor, string $sourceType, int $sourceId): int
    {
        $permission = match ($sourceType) {
            'hr_payroll_accrual' => 'hr.payroll.approve',
            'hr_payroll_payment' => 'hr.payroll.pay',
            'hr_payroll_remittance' => 'hr.payroll.remit',
            'hr_advance' => 'hr.advances.approve',
            default => throw new AuthorizationException,
        };
        if ($actor->current_branch_id !== $branch->id || ! $actor->can($permission)
            || ! $actor->branches()->whereKey($branch->id)->where('branches.is_active', true)->exists()) {
            throw new AuthorizationException;
        }

        return $this->reverseEntry($branch, $entryId, $date, $reason, $actor, $sourceType, $sourceId);
    }

    private function reverseEntry(Branch $branch, int $entryId, string $date, string $reason, ?User $actor, ?string $sourceType, ?int $sourceId): int
    {
        $this->assertBranchMember($branch, $actor);
        Validator::make(compact('date', 'reason'), [
            'date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
        ])->validate();

        return DB::transaction(function () use ($branch, $entryId, $date, $reason, $actor, $sourceType, $sourceId): int {
            $lockedBranch = Branch::query()->lockForUpdate()->findOrFail($branch->getKey());
            $entry = DB::table('journal_entries')->where('branch_id', $branch->getKey())->where('id', $entryId)->first();
            if ($entry === null) {
                throw ValidationException::withMessages(['entry' => 'Journal entry not found in this branch.']);
            }
            if ($entry->source_type !== $sourceType || ($sourceType !== null && (int) $entry->source_id !== $sourceId)) {
                throw ValidationException::withMessages(['entry' => 'Correct this entry through its original billing transaction.']);
            }
            if ($entry->reverses_entry_id !== null || DB::table('journal_entries')->where('branch_id', $branch->getKey())->where('reverses_entry_id', $entryId)->exists()) {
                throw ValidationException::withMessages(['entry' => 'This journal entry cannot be reversed.']);
            }
            if ($date < $entry->entry_date) {
                throw ValidationException::withMessages(['date' => 'A reversal cannot precede the original entry.']);
            }
            $lines = DB::table('journal_lines')->where('branch_id', $branch->getKey())->where('journal_entry_id', $entryId)
                ->orderBy('id')->get()->map(fn (object $line): array => [
                    'account_id' => (int) $line->accounting_account_id,
                    'debit' => (int) $line->credit,
                    'credit' => (int) $line->debit,
                ])->all();

            return $this->write($lockedBranch, $date, $reason, $lines, $actor, $entry->currency, null, null, $entryId, true);
        }, attempts: 3);
    }

    /**
     * @param  list<array{account_id: int, debit: int, credit: int}>  $lines
     */
    private function write(Branch $branch, string $date, string $description, array $lines, ?User $actor, string $currency, ?string $sourceType, ?int $sourceId, ?int $reversesId, bool $allowInactive): int
    {
        $book = DB::table('accounting_books')->where('branch_id', $branch->getKey())->lockForUpdate()->first();
        if ($book === null || $book->activated_on === null) {
            throw ValidationException::withMessages(['activation' => 'Accounting is not active for this branch.']);
        }
        if ($date < $book->activated_on) {
            throw ValidationException::withMessages(['date' => 'An entry cannot precede accounting activation.']);
        }
        if ($branch->currency !== $book->currency || $currency !== $book->currency) {
            throw ValidationException::withMessages(['currency' => 'The branch currency differs from the accounting book currency.']);
        }
        if ($book->closed_through !== null && $date <= $book->closed_through) {
            throw ValidationException::withMessages(['date' => 'This accounting period is closed.']);
        }
        if ($sourceType !== null && DB::table('journal_entries')->where('branch_id', $branch->getKey())->where('source_type', $sourceType)->where('source_id', $sourceId)->exists()) {
            throw ValidationException::withMessages(['source' => 'This source has already been posted.']);
        }
        $accountIds = collect($lines)->pluck('account_id')->unique()->all();
        $accounts = DB::table('accounting_accounts')->where('branch_id', $branch->getKey())->whereIn('id', $accountIds);
        if (! $allowInactive) {
            $accounts->where('is_active', true);
        }
        if ($accounts->count() !== count($accountIds)) {
            throw ValidationException::withMessages(['lines' => 'All accounts must be active accounts in this branch.']);
        }
        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            if (($line['debit'] > 0) === ($line['credit'] > 0)) {
                throw ValidationException::withMessages(['lines' => 'Each line must have either a debit or a credit.']);
            }
            $debits += (int) $line['debit'];
            $credits += (int) $line['credit'];
        }
        if ($debits === 0 || $debits !== $credits) {
            throw ValidationException::withMessages(['lines' => 'Journal entries must balance.']);
        }
        $id = DB::table('journal_entries')->insertGetId([
            'branch_id' => $branch->getKey(), 'number' => $book->next_entry_number,
            'entry_date' => $date, 'currency' => $currency, 'description' => $description,
            'source_type' => $sourceType, 'source_id' => $sourceId,
            'reverses_entry_id' => $reversesId, 'created_by' => $actor?->getKey(),
            'created_at' => now(),
        ]);
        foreach ($lines as $line) {
            DB::table('journal_lines')->insert([
                'branch_id' => $branch->getKey(), 'journal_entry_id' => $id,
                'accounting_account_id' => $line['account_id'], 'debit' => $line['debit'], 'credit' => $line['credit'],
            ]);
        }
        DB::table('accounting_books')->where('branch_id', $branch->getKey())->update(['next_entry_number' => $book->next_entry_number + 1]);

        return $id;
    }

    private function assertBranchMember(Branch $branch, ?User $actor): void
    {
        if ($actor !== null && ! $branch->users()->whereKey($actor->getKey())->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }
    }
}

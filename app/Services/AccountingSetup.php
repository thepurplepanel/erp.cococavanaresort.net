<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingSetup
{
    /** @var array<string, array{name: string, type: string}> */
    public const SYSTEM_ACCOUNTS = [
        '1100' => ['name' => 'Guest receivables', 'type' => 'asset'],
        '2100' => ['name' => 'Tax payable', 'type' => 'liability'],
        '2200' => ['name' => 'Guest deposits', 'type' => 'liability'],
        '2300' => ['name' => 'Service charges payable', 'type' => 'liability'],
        '4100' => ['name' => 'Room revenue', 'type' => 'income'],
        '3000' => ['name' => 'Opening balance equity', 'type' => 'equity'],
    ];

    /** @var array<string, array{name: string, type: string}> */
    public const DEFAULT_ACCOUNTS = [
        '4900' => ['name' => 'Other income', 'type' => 'income'],
        '5100' => ['name' => 'Utilities', 'type' => 'expense'],
        '5200' => ['name' => 'Housekeeping', 'type' => 'expense'],
        '5300' => ['name' => 'Supplies', 'type' => 'expense'],
        '5400' => ['name' => 'Repairs and maintenance', 'type' => 'expense'],
        '5500' => ['name' => 'Payment processing fees', 'type' => 'expense'],
    ];

    public function activate(Branch $branch, ?User $actor = null): void
    {
        if ($actor !== null && ! $branch->users()->whereKey($actor->id)->exists()) {
            throw new AuthorizationException('You are not assigned to this branch.');
        }
        DB::transaction(function () use ($branch, $actor): void {
            $branch = Branch::query()->lockForUpdate()->findOrFail($branch->id);
            $book = DB::table('accounting_books')->where('branch_id', $branch->id)->first();
            if ($book?->activated_on !== null) {
                throw ValidationException::withMessages(['activation' => 'Accounting is already active for this branch.']);
            }
            if ($branch->folioItems()->exists() || $branch->payments()->exists()) {
                throw ValidationException::withMessages(['activation' => 'Accounting cannot start while this branch has existing folio items or payments. Clear trial transactions through your normal data-reset process first.']);
            }
            if ($branch->folios()->where('currency', '!=', $branch->currency)->exists()) {
                throw ValidationException::withMessages(['activation' => 'All existing folios must use the branch currency.']);
            }
            if (DB::table('journal_entries')->where('branch_id', $branch->id)->exists()) {
                throw ValidationException::withMessages(['activation' => 'Accounting cannot start with existing journal entries.']);
            }
            $unmapped = DB::table('payment_methods as methods')
                ->leftJoin('accounting_accounts as accounts', function ($join): void {
                    $join->on('accounts.id', '=', 'methods.accounting_account_id')->on('accounts.branch_id', '=', 'methods.branch_id');
                })
                ->where('methods.branch_id', $branch->id)->where('methods.is_active', true)
                ->where(function ($query): void {
                    $query->whereNull('accounts.id')->orWhere('accounts.type', '!=', 'asset')
                        ->orWhereNull('accounts.financial_kind')->orWhere('accounts.is_active', false);
                })->exists();
            if ($unmapped) {
                throw ValidationException::withMessages(['activation' => 'Map every active payment method to an active financial account first.']);
            }
            foreach (self::SYSTEM_ACCOUNTS + self::DEFAULT_ACCOUNTS as $code => $account) {
                if (DB::table('accounting_accounts')->where('branch_id', $branch->id)->where('code', $code)->exists()) {
                    throw ValidationException::withMessages(['activation' => "Account code {$code} is reserved for accounting setup."]);
                }
                DB::table('accounting_accounts')->insert([
                    'branch_id' => $branch->id, 'code' => $code, 'name' => $account['name'],
                    'type' => $account['type'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if ($book === null) {
                DB::table('accounting_books')->insert([
                    'branch_id' => $branch->id, 'next_entry_number' => 1,
                    'currency' => $branch->currency, 'activated_on' => now($branch->timezone)->toDateString(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                DB::table('accounting_books')->where('branch_id', $branch->id)->update([
                    'currency' => $branch->currency, 'activated_on' => now($branch->timezone)->toDateString(), 'updated_at' => now(),
                ]);
            }
            DB::table('accounting_events')->insert([
                'branch_id' => $branch->id, 'created_by' => $actor?->id, 'event' => 'activated',
                'details' => json_encode(['currency' => $branch->currency], JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }, attempts: 3);
    }
}

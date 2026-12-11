<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Branch;
use App\Models\Folio;
use App\Models\FolioItem;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingBilling
{
    public function __construct(private AccountingLedger $ledger) {}

    public function paymentAccount(Branch $branch, Folio $folio, int $methodId): ?int
    {
        if (! $this->active($branch, $folio)) {
            return null;
        }
        $account = DB::table('payment_methods as methods')
            ->join('accounting_accounts as accounts', function ($join): void {
                $join->on('accounts.id', '=', 'methods.accounting_account_id')->on('accounts.branch_id', '=', 'methods.branch_id');
            })
            ->where('methods.branch_id', $branch->id)->where('methods.id', $methodId)
            ->where('accounts.type', 'asset')->whereNotNull('accounts.financial_kind')->where('accounts.is_active', true)->lockForUpdate()
            ->value('accounts.id');
        if ($account === null) {
            throw ValidationException::withMessages(['paymentMethodId' => 'This payment method must be mapped to an active financial account.']);
        }

        return (int) $account;
    }

    public function itemChanged(Branch $branch, Folio $folio, FolioItem $item, bool $void, ?User $actor): void
    {
        if (! $this->active($branch, $folio)) {
            return;
        }
        $accounts = $this->systemAccounts($branch);
        $direction = $void ? -1 : 1;
        $amount = $direction * $item->amount;
        $tax = $direction * $item->tax_amount;
        $service = $direction * $item->service_amount;
        $lines = [];
        $this->add($lines, $accounts['1100'], $amount + $tax + $service);
        $this->add($lines, $accounts['4100'], -$amount);
        $this->add($lines, $accounts['2100'], -$tax);
        $this->add($lines, $accounts['2300'], -$service);
        $date = $void ? now($branch->timezone)->toDateString() : $item->posted_on->toDateString();
        $this->assertOpenDate($branch, $date);
        $this->allocate($branch, $folio, $accounts, $lines, $date);
        $this->post($branch, $date, $void ? 'Voided folio item' : 'Folio item', $lines, $actor, $void ? 'folio_item_void' : 'folio_item', $item->id);
    }

    public function paymentChanged(Branch $branch, Folio $folio, Payment $payment, bool $void, ?User $actor): void
    {
        if (! $this->active($branch, $folio)) {
            return;
        }
        if ($payment->accounting_account_id === null) {
            throw ValidationException::withMessages(['payment' => 'This payment has no accounting account snapshot.']);
        }
        if ($void && ! DB::table('accounting_accounts')->where('branch_id', $branch->id)
            ->where('id', $payment->accounting_account_id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['payment' => "Reactivate the payment's original financial account before voiding it."]);
        }
        $accounts = $this->systemAccounts($branch);
        $amount = $payment->amount * ($payment->type === PaymentType::Refund ? -1 : 1) * ($void ? -1 : 1);
        $lines = [];
        $this->add($lines, (int) $payment->accounting_account_id, $amount);
        $this->add($lines, $accounts['2200'], -$amount);
        $date = now($branch->timezone)->toDateString();
        $this->assertOpenDate($branch, $date);
        $this->allocate($branch, $folio, $accounts, $lines, $date);
        $this->post($branch, $date, $void ? 'Voided payment' : 'Payment', $lines, $actor, $void ? 'payment_void' : 'payment', $payment->id);
    }

    private function active(Branch $branch, Folio $folio): bool
    {
        $locked = Branch::query()->lockForUpdate()->findOrFail($branch->id);
        $book = DB::table('accounting_books')->where('branch_id', $branch->id)->lockForUpdate()->first();
        if ($book === null || $book->activated_on === null) {
            return false;
        }
        if ($locked->currency !== $book->currency || $folio->currency !== $book->currency) {
            throw ValidationException::withMessages(['currency' => 'The folio and branch must use the accounting book currency.']);
        }

        return true;
    }

    private function assertOpenDate(Branch $branch, string $date): void
    {
        $book = DB::table('accounting_books')->where('branch_id', $branch->id)->lockForUpdate()->first();
        if ($date < $book->activated_on || ($book->closed_through !== null && $date <= $book->closed_through)) {
            throw ValidationException::withMessages(['date' => 'This date is outside an open accounting period.']);
        }
    }

    /** @return array<string, int> */
    private function systemAccounts(Branch $branch): array
    {
        $accounts = DB::table('accounting_accounts')->where('branch_id', $branch->id)
            ->whereIn('code', array_keys(AccountingSetup::SYSTEM_ACCOUNTS))->where('is_active', true)->lockForUpdate()
            ->pluck('id', 'code')->map(fn ($id): int => (int) $id)->all();
        if (count($accounts) !== count(AccountingSetup::SYSTEM_ACCOUNTS)) {
            throw ValidationException::withMessages(['accounting' => 'Accounting system accounts are missing or inactive.']);
        }

        return $accounts;
    }

    /** @param array<int, int> $lines */
    private function allocate(Branch $branch, Folio $folio, array $accounts, array &$lines, string $date): void
    {
        $charges = (int) $folio->items()->whereNull('voided_at')->sum(DB::raw('amount + tax_amount + service_amount'));
        $received = (int) $folio->payments()->where('status', PaymentStatus::Completed->value)
            ->whereIn('type', [PaymentType::Payment->value, PaymentType::Deposit->value])->sum('amount');
        $refunded = (int) $folio->payments()->where('status', PaymentStatus::Completed->value)
            ->where('type', PaymentType::Refund->value)->sum('amount');
        $allocated = $charges - max($charges - $received + $refunded, 0);
        $row = DB::table('accounting_folio_allocations')->where('branch_id', $branch->id)->where('folio_id', $folio->id)->lockForUpdate()->first();
        if ($row !== null && $date < $row->last_entry_date) {
            throw ValidationException::withMessages(['date' => 'This folio already has later accounting activity. Post its transactions in date order.']);
        }
        $difference = $allocated - (int) ($row->allocated ?? 0);
        if ($row === null) {
            DB::table('accounting_folio_allocations')->insert(['branch_id' => $branch->id, 'folio_id' => $folio->id, 'allocated' => $allocated, 'last_entry_date' => $date]);
        } else {
            DB::table('accounting_folio_allocations')->where('branch_id', $branch->id)->where('folio_id', $folio->id)->update(['allocated' => $allocated, 'last_entry_date' => $date]);
        }
        $this->add($lines, $accounts['2200'], $difference);
        $this->add($lines, $accounts['1100'], -$difference);
    }

    /** @param array<int, int> $lines */
    private function add(array &$lines, int $account, int $debit): void
    {
        $lines[$account] = ($lines[$account] ?? 0) + $debit;
    }

    /** @param array<int, int> $amounts */
    private function post(Branch $branch, string $date, string $description, array $amounts, ?User $actor, string $source, int $sourceId): void
    {
        $lines = [];
        foreach ($amounts as $account => $amount) {
            if ($amount !== 0) {
                $lines[] = ['account_id' => $account, 'debit' => max($amount, 0), 'credit' => max(-$amount, 0)];
            }
        }
        if ($lines !== []) {
            $this->ledger->post($branch, $date, $description, $lines, $actor, $source, $sourceId);
        }
    }
}

<?php

namespace App\Services;

use App\Models\Branch;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AccountingReports
{
    public const LEDGER_HEADERS = ['Date', 'Entry', 'Code', 'Account', 'Description', 'Source', 'Posted by', 'Debit', 'Credit', 'Running balance'];

    public const LEDGER_NOTE = 'Running balances are debit-positive and credit-negative.';

    /** @return array<string, string> */
    public function types(): array
    {
        return ['ledger' => 'General ledger', 'trial' => 'Trial balance', 'income' => 'Income statement', 'balance' => 'Balance sheet'];
    }

    /** @return array{type: string, from: string, to: string} */
    public function validate(array $input): array
    {
        return Validator::make($input, [
            'type' => ['required', Rule::in(array_keys($this->types()))],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
    }

    /**
     * @param  array{type: string, from: string, to: string}  $filters
     * @return array{headers: list<string>, rows: list<list<string>>, notes: list<string>, has_more: bool}
     */
    public function report(Branch $branch, array $filters, int $page = 1): array
    {
        $type = $filters['type'];
        if ($type === 'ledger') {
            $rows = [];
            $start = ($page - 1) * 100;
            $hasMore = false;
            foreach ($this->ledgerRows($branch, $filters) as $index => $row) {
                if ($index < $start) {
                    continue;
                }
                if (count($rows) === 100) {
                    $hasMore = true;
                    break;
                }
                $rows[] = $row;
            }

            return ['headers' => self::LEDGER_HEADERS, 'rows' => $rows, 'notes' => [self::LEDGER_NOTE], 'has_more' => $hasMore];
        }

        $from = $type === 'income' ? $filters['from'] : null;
        $accounts = $this->balances($branch, $filters['to'], $from);
        $rows = [];
        $notes = [];
        if ($type === 'trial') {
            $totalDebit = 0;
            $totalCredit = 0;
            foreach ($accounts as $account) {
                $balance = (int) $account->debit - (int) $account->credit;
                $totalDebit += max($balance, 0);
                $totalCredit += max(-$balance, 0);
                $rows[] = [$account->code, $account->name, $account->type, $this->money(max($balance, 0)), $this->money(max(-$balance, 0))];
            }
            $notes[] = 'Total debit: '.$this->money($totalDebit).'; total credit: '.$this->money($totalCredit);
            $difference = $totalDebit - $totalCredit;
            $notes[] = $difference === 0
                ? 'Balanced: debits equal credits.'
                : 'Out of balance: '.($difference > 0 ? 'debits exceed credits' : 'credits exceed debits').' by '.$this->money(abs($difference));
            $notes[] = 'A balance check does not verify the accuracy or completeness of entries.';

            return ['headers' => ['Code', 'Account', 'Type', 'Debit', 'Credit'], 'rows' => $rows, 'notes' => $notes, 'has_more' => false];
        }
        if ($type === 'income') {
            $net = 0;
            $totalIncome = 0;
            $totalExpenses = 0;
            foreach ($accounts->whereIn('type', ['income', 'expense'])->sortBy(fn (object $account): int => $account->type === 'income' ? 0 : 1) as $account) {
                $value = $account->type === 'income'
                    ? (int) $account->credit - (int) $account->debit
                    : (int) $account->debit - (int) $account->credit;
                if ($account->type === 'income') {
                    $totalIncome += $value;
                } else {
                    $totalExpenses += $value;
                }
                $net += $account->type === 'income' ? $value : -$value;
                $rows[] = [$account->code, $account->name, ucfirst($account->type), $this->money($value)];
            }
            $notes[] = 'Total income: '.$this->money($totalIncome).'; total expenses: '.$this->money($totalExpenses);
            $notes[] = 'Net income: '.$this->money($net);

            return ['headers' => ['Code', 'Account', 'Type', 'Amount'], 'rows' => $rows, 'notes' => $notes, 'has_more' => false];
        }

        $netIncome = 0;
        $assets = 0;
        $liabilities = 0;
        $equity = 0;
        foreach ($accounts->sortBy(fn (object $account): int => match ($account->type) {
            'asset' => 0,
            'liability' => 1,
            'equity' => 2,
            default => 3,
        }) as $account) {
            $debitBalance = (int) $account->debit - (int) $account->credit;
            if (in_array($account->type, ['income', 'expense'], true)) {
                $netIncome -= $debitBalance;

                continue;
            }
            $value = $account->type === 'asset' ? $debitBalance : -$debitBalance;
            if ($account->type === 'asset') {
                $assets += $value;
            } elseif ($account->type === 'liability') {
                $liabilities += $value;
            } elseif ($account->type === 'equity') {
                $equity += $value;
            }
            $rows[] = [$account->code, $account->name, ucfirst($account->type), $this->money($value)];
        }
        $rows[] = ['', 'Accumulated income / loss', 'Equity', $this->money($netIncome)];
        $totalEquity = $equity + $netIncome;
        $liabilitiesAndEquity = $liabilities + $totalEquity;
        $notes[] = 'Assets: '.$this->money($assets).'; liabilities and equity: '.$this->money($liabilitiesAndEquity);
        $notes[] = 'Liabilities: '.$this->money($liabilities).'; equity including accumulated income / loss: '.$this->money($totalEquity);
        $difference = $assets - $liabilitiesAndEquity;
        $notes[] = $difference === 0
            ? 'Balanced: assets equal liabilities and equity.'
            : 'Out of balance: '.($difference > 0 ? 'assets exceed liabilities and equity' : 'liabilities and equity exceed assets').' by '.$this->money(abs($difference));
        $notes[] = 'A balance check does not verify the accuracy or completeness of entries.';

        return ['headers' => ['Code', 'Account', 'Type', 'Amount'], 'rows' => $rows, 'notes' => $notes, 'has_more' => false];
    }

    /**
     * @param  array{type: string, from: string, to: string}  $filters
     * @return Generator<int, list<string>>
     */
    public function ledgerRows(Branch $branch, array $filters): Generator
    {
        $openingDate = CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'])->subDay()->toDateString();
        $accounts = $this->balances($branch, $openingDate);
        $lines = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounting_accounts as a', 'a.id', '=', 'l.accounting_account_id')
            ->leftJoin('journal_entries as original', 'original.id', '=', 'e.reverses_entry_id')
            ->leftJoin('users as creator', 'creator.id', '=', 'e.created_by')
            ->where('l.branch_id', $branch->id)->whereBetween('e.entry_date', [$filters['from'], $filters['to']])
            ->orderBy('a.code')->orderBy('e.entry_date')->orderBy('e.number')->orderBy('l.id')
            ->select(['e.entry_date', 'e.number', 'e.description', 'e.source_type', 'e.source_id',
                'original.number as original_number', 'creator.name as creator_name', 'a.id as account_id', 'l.debit', 'l.credit'])
            ->cursor()->getIterator();
        $lines->rewind();
        foreach ($accounts as $account) {
            $balance = (int) $account->debit - (int) $account->credit;
            $hasLine = $lines->valid() && (int) $lines->current()->account_id === (int) $account->id;
            if ($balance === 0 && ! $hasLine) {
                continue;
            }
            yield [$filters['from'], '', $account->code, $account->name, 'Opening balance', '', '', '', '', $this->money($balance)];
            while ($lines->valid() && (int) $lines->current()->account_id === (int) $account->id) {
                $line = $lines->current();
                $balance += (int) $line->debit - (int) $line->credit;
                $source = $line->source_type !== null
                    ? str_replace('_', ' ', $line->source_type).' #'.$line->source_id
                    : ($line->original_number !== null ? 'Reversal of #'.$line->original_number : 'Manual');
                yield [$line->entry_date, (string) $line->number, $account->code, $account->name, $line->description, $source, $line->creator_name ?? 'System',
                    $this->money((int) $line->debit), $this->money((int) $line->credit), $this->money($balance)];
                $lines->next();
            }
        }
    }

    /** @return Collection<int, object> */
    public function balances(Branch $branch, string $to, ?string $from = null): Collection
    {
        $totals = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.branch_id', $branch->id)->where('e.entry_date', '<=', $to)
            ->when($from !== null, fn ($query) => $query->where('e.entry_date', '>=', $from))
            ->select('l.accounting_account_id')->selectRaw('SUM(l.debit) as debit, SUM(l.credit) as credit')
            ->groupBy('l.accounting_account_id');

        return DB::table('accounting_accounts as a')->leftJoinSub($totals, 'totals', 'totals.accounting_account_id', '=', 'a.id')
            ->where('a.branch_id', $branch->id)->orderBy('a.code')
            ->select('a.id', 'a.code', 'a.name', 'a.type', 'a.financial_kind', 'a.is_active')
            ->selectRaw('COALESCE(totals.debit, 0) as debit, COALESCE(totals.credit, 0) as credit')->get();
    }

    public function money(int $amount): string
    {
        return MoneyAmount::fromMinorUnits($amount);
    }
}

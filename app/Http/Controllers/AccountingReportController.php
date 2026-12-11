<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use App\Services\AccountingReports;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountingReportController extends Controller
{
    public function print(Request $request, AccountingReports $reports): View
    {
        [$branch, $filters] = $this->context($request, $reports);
        $page = (int) ($request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']])['page'] ?? 1);

        return view('pages.accounting-print', [
            'branch' => $branch, 'filters' => $filters, 'title' => $reports->types()[$filters['type']],
            'report' => $reports->report($branch, $filters, $page), 'page' => $page,
        ]);
    }

    public function export(Request $request, AccountingReports $reports): StreamedResponse
    {
        [$branch, $filters] = $this->context($request, $reports);
        if ($filters['type'] === 'ledger') {
            $headers = AccountingReports::LEDGER_HEADERS;
            $rows = $reports->ledgerRows($branch, $filters);
            $notes = [AccountingReports::LEDGER_NOTE];
        } else {
            $report = $reports->report($branch, $filters);
            $headers = $report['headers'];
            $rows = $report['rows'];
            $notes = $report['notes'];
        }

        return response()->streamDownload(function () use ($headers, $rows, $notes): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new RuntimeException('Unable to open the report export stream.');
            }
            fputcsv($output, $headers, ',', '"', '');
            foreach ($rows as $row) {
                $cells = array_map(static function (string $cell): string {
                    if (preg_match('/^[\t\r\n]/u', $cell) === 1
                        || (! is_numeric($cell) && preg_match('/^[\x00-\x20]*[=+\-@]/u', $cell) === 1)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, $row);
                fputcsv($output, $cells, ',', '"', '');
            }
            foreach ($notes as $note) {
                fputcsv($output, [$note], ',', '"', '');
            }
            fclose($output);
        }, "accounting-{$filters['type']}-{$filters['from']}-{$filters['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{Branch, array{type: string, from: string, to: string}} */
    private function context(Request $request, AccountingReports $reports): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('accounting.view'), 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $branch->is_active && $user->branches()->whereKey($branch->id)->exists(), 403);
        abort_unless(DB::table('accounting_books')->where('branch_id', $branch->id)->whereNotNull('activated_on')->exists(), 404);

        return [$branch, $reports->validate($request->query())];
    }
}

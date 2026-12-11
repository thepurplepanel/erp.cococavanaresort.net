<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use App\Services\HrReports;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HrReportController extends Controller
{
    public function print(Request $request, HrReports $reports): Response
    {
        [$branch, $filters, $report] = $this->build($request, $reports);

        return response()->view('pages.hr.reports-print', compact('branch', 'filters', 'report'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, HrReports $reports): StreamedResponse
    {
        [, $filters, $report] = $this->build($request, $reports);

        return response()->streamDownload(function () use ($report): void {
            $stream = fopen('php://output', 'w');
            if ($stream === false) {
                throw new RuntimeException('Unable to open the report export stream.');
            }
            fputcsv($stream, $report['headers'], ',', '"', '');
            foreach ($report['rows'] as $row) {
                $cells = array_map(static function (string $cell): string {
                    if (preg_match('/^[\t\r\n]/u', $cell) === 1
                        || (! is_numeric($cell) && preg_match('/^[\x00-\x20]*[=+\-@]/u', $cell) === 1)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, $row);
                fputcsv($stream, $cells, ',', '"', '');
            }
            fclose($stream);
        }, "hr-{$filters['type']}-{$filters['from']}-{$filters['to']}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array{Branch, array{type: string, from: string, to: string}, array{title: string, headers: list<string>, rows: list<list<string>>, note: string}} */
    private function build(Request $request, HrReports $reports): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch, 403);
        $filters = $reports->validate($request->query());

        return [$branch, $filters, $reports->report($branch, $user, $filters)];
    }
}

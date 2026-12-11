<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function export(Request $request, ReportService $reports): StreamedResponse
    {
        [$branch, $filters, $showValues] = $this->authorizeReport($request, $reports);
        $type = $filters['type'];
        $records = $type === 'forecast'
            ? $reports->forecast($branch, $filters['from'], $filters['to'])
            : $reports->query($branch, $type, $filters['from'], $filters['to'], $filters)->cursor();

        return response()->streamDownload(function () use ($records, $reports, $branch, $type, $showValues): void {
            $output = fopen('php://output', 'w');
            if ($output === false) {
                throw new RuntimeException('Unable to open the report export stream.');
            }

            fputcsv($output, $reports->headers($type, $showValues), ',', '"', '');
            foreach ($records as $record) {
                $row = $reports->row($type, $record, $branch, $showValues);
                $cells = array_map(static function (string $cell): string {
                    if (preg_match('/^[\t\r\n]/u', $cell) === 1
                        || (! is_numeric($cell) && preg_match('/^[\x00-\x20]*[=+\-@]/u', $cell) === 1)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, array_values($row));
                fputcsv($output, $cells, ',', '"', '');
            }
            fclose($output);
        }, "report-{$type}-{$filters['from']}-{$filters['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function print(Request $request, ReportService $reports): View
    {
        [$branch, $filters, $showValues] = $this->authorizeReport($request, $reports);
        $type = $filters['type'];
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1']])['page'] ?? 1;
        if ($type === 'forecast') {
            $summaries = [];
            $records = $reports->forecastPage($branch, $filters['from'], $filters['to'], (int) $page);
        } else {
            $query = $reports->query($branch, $type, $filters['from'], $filters['to'], $filters);
            $summaries = $reports->summaries($query, $type, $filters['from'], $filters['to'], $branch, $showValues);
            $records = $query->paginate(25, ['*'], 'page', (int) $page);
        }
        $records->withQueryString();

        return view('pages.reports-print', [
            'branch' => $branch,
            'filters' => $filters,
            'title' => $reports->types()[$type],
            'headers' => $reports->headers($type, $showValues),
            'summaries' => $summaries,
            'rows' => $records->getCollection()->map(fn (object $record) => $reports->row($type, $record, $branch, $showValues)),
            'page' => $records->currentPage(),
            'lastPage' => $records->lastPage(),
        ]);
    }

    /** @return array{Branch, array<string, mixed>, bool} */
    private function authorizeReport(Request $request, ReportService $reports): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $branch = $user->currentBranch()->first();
        abort_unless($branch instanceof Branch && $branch->is_active && $user->branches()->whereKey($branch->id)->exists(), 403);

        $filters = $reports->validate($branch, $request->query());
        abort_unless($reports->canView($user, $filters['type']), 403);

        return [$branch, $filters, $user->can('reports.finance')];
    }
}

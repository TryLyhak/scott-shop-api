<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReportRequest;
use App\Services\AuditLogger;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    // The screen shows at most this many rows; the CSV export always has all of them
    private const SCREEN_ROWS = 500;

    public function __construct(private ReportService $reports, private AuditLogger $audit) {}

    // GET /api/v1/admin/reports/{type}  (needs reports.view)
    public function show(ReportRequest $request, string $type): JsonResponse
    {
        [$from, $to] = $request->range();
        $report = $this->reports->build($type, $from, $to);

        // One row more than shown, to know whether the list was cut
        $rows = $report['rows']->take(self::SCREEN_ROWS + 1)->values()->all();

        return response()->json([
            'data' => [
                'type' => $type,
                // Inventory is the stock right now: it has no dates
                'date_from' => in_array($type, ReportService::DATED_TYPES, true) ? $from : null,
                'date_to' => in_array($type, ReportService::DATED_TYPES, true) ? $to : null,
                'columns' => collect(ReportService::COLUMNS[$type])
                    ->map(fn (string $kind, string $key) => ['key' => $key, 'kind' => $kind])
                    ->values(),
                'rows' => array_slice($rows, 0, self::SCREEN_ROWS),
                'truncated' => count($rows) > self::SCREEN_ROWS,
                'summary' => $report['summary'],
                'generated_at' => now(),
            ],
        ]);
    }

    // GET /api/v1/admin/reports/{type}/export  (needs reports.export): the whole report as CSV
    public function export(ReportRequest $request, string $type): StreamedResponse
    {
        [$from, $to] = $request->range();
        $dated = in_array($type, ReportService::DATED_TYPES, true);
        $columns = ReportService::COLUMNS[$type];
        $report = $this->reports->build($type, $from, $to);

        // Every export is written to the audit trail (who, which report, which days)
        $this->audit->record(
            $request->user(),
            'report.exported',
            "Exported the {$type} report".($dated ? " ({$from} to {$to})." : ' (stock now).'),
            null,
            ['type' => $type, 'date_from' => $dated ? $from : null, 'date_to' => $dated ? $to : null],
        );

        $fileName = $dated
            ? "scott-shop-{$type}-{$from}-to-{$to}.csv"
            : "scott-shop-{$type}-".CarbonImmutable::now(config('shop.timezone'))->toDateString().'.csv';

        // Streamed: rows are written one by one, so a big report never sits in memory
        return response()->streamDownload(function () use ($report, $columns) {
            $out = fopen('php://output', 'w');
            // The UTF-8 "BOM": tells Excel the file is UTF-8, so Khmer names show correctly
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn (string $key) => ReportService::CSV_TITLES[$key], array_keys($columns)), ',', '"', '');

            foreach ($report['rows'] as $row) {
                $line = [];
                foreach ($columns as $key => $kind) {
                    $line[] = self::csvCell($row[$key], $kind);
                }
                fputcsv($out, $line, ',', '"', '');
            }

            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * One CSV cell. Text that starts with = + - @ tab or CR could run as a formula when
     * the file is opened in Excel ("CSV injection"), so it gets a ' in front: it then
     * shows as plain text. Numbers are written as numbers.
     */
    public static function csvCell(mixed $value, string $kind): string
    {
        $text = match ($kind) {
            'money' => number_format((float) $value, 2, '.', ''),
            'int' => (string) (int) $value,
            'datetime' => $value ? CarbonImmutable::parse($value)->setTimezone(config('shop.timezone'))->format('Y-m-d H:i') : '',
            default => (string) ($value ?? ''),
        };

        if ($kind === 'text' && $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }
}

<?php

namespace App\Services;

use App\Exports\LogSheet;
use App\Exports\LogsWorkbook;
use App\Exports\ReportExport;
use App\Jobs\RunExport;
use App\Models\Export;
use App\Models\ExportLog;
use App\Models\User;
use App\Services\Logs\LogRegistry;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Log and report exports. Requests are stored in `exports`, built by the queued RunExport job, downloadable by the
 * requester for attendance.exports.ttl_hours, and every finished export writes an export_logs row.
 */
class ExportService
{
    public function __construct(private ReportService $reports) {}

    /** @param list<string> $types */
    public function requestLogs(User $user, array $types, array $filters, string $format): Export
    {
        $types = array_values(array_unique($types));
        foreach ($types as $type) {
            if (! in_array($type, LogRegistry::keys(), true) || ! LogRegistry::canAccess($user, $type)) {
                throw new AuthorizationException("You may not export the {$type} log.");
            }
        }
        if ($types === []) {
            throw ValidationException::withMessages(['types' => 'Choose at least one log.']);
        }
        if ($format !== 'xlsx' && count($types) > 1) {
            throw ValidationException::withMessages(['format' => 'Several logs at once can only be exported as one XLSX workbook.']);
        }
        if ($format === 'pdf' && LogRegistry::query($types[0], $filters)->count() > config('attendance.exports.pdf_max_rows')) {
            throw ValidationException::withMessages(['format' => 'Too many rows for PDF (max '.config('attendance.exports.pdf_max_rows').'). Use XLSX or CSV.']);
        }

        return $this->queue($user, 'logs', $types, $filters, $format);
    }

    public function requestReport(User $user, string $type, array $filters, string $format): Export
    {
        return $this->queue($user, 'report', [$type], $filters, $format);
    }

    private function queue(User $user, string $kind, array $types, array $filters, string $format): Export
    {
        $export = Export::create([
            'requested_by' => $user->id, 'kind' => $kind, 'log_types' => $types,
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== ''), 'format' => $format, 'status' => 'queued',
        ]);
        RunExport::dispatch($export->id);

        return $export;
    }

    /** Runs inside the RunExport job. */
    public function build(Export $export): void
    {
        $export->update(['status' => 'processing']);
        $disk = config('attendance.exports.disk');
        $path = 'exports/'.Str::uuid().'.'.$export->format;
        $filters = $export->filters ?? [];

        try {
            if ($export->kind === 'report') {
                $withScores = $export->requester?->can('view-verification-details') ?? false;
                $type = $export->log_types[0];
                $report = $export->format === 'pdf' // PDF needs every row at once; it is capped at pdf_max_rows
                    ? $this->reports->run($type, $filters, $withScores)
                    : $this->reports->stream($type, $filters, $withScores);
                $rows = $this->writeReport($report, $export->format, $path, $disk);
            } else {
                $rows = array_sum(array_map(fn ($t) => LogRegistry::query($t, $filters)->count(), $export->log_types));
                $this->writeLogs($export, $path, $disk);
            }
        } catch (\Throwable $e) {
            $export->update(['status' => 'failed', 'error' => substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }

        $export->update([
            'status' => 'ready', 'file_path' => $path, 'row_count' => $rows,
            'expires_at' => now()->addHours((int) config('attendance.exports.ttl_hours')),
        ]);
        $this->log($export->requester, $export->kind, $export->log_types, $filters, $export->format, $rows, $export->id);
    }

    private function writeLogs(Export $export, string $path, string $disk): void
    {
        $filters = $export->filters ?? [];
        $type = $export->log_types[0];

        match ($export->format) {
            'xlsx' => Excel::store(new LogsWorkbook($export->log_types, $filters, [
                'Application' => config('app.name'), 'Export ID' => $export->id, 'Requested by' => $export->requester?->name,
                'Generated' => now()->toDateTimeString(), 'Filters' => $filters ?: 'none',
                'Note' => 'Face templates and photos are never exported; photos appear as reference IDs only.',
            ]), $path, $disk, ExcelFormat::XLSX),
            'csv' => Excel::store(new LogSheet($type, $filters), $path, $disk, ExcelFormat::CSV),
            'pdf' => Storage::disk($disk)->put($path, Pdf::loadView('exports.pdf', [
                'title' => LogRegistry::get($type)['label'], 'generatedAt' => now()->toDateTimeString(), 'filters' => $filters,
                'columns' => LogRegistry::get($type)['columns'], 'totals' => [],
                'rows' => LogRegistry::query($type, $filters)->limit(config('attendance.exports.pdf_max_rows'))->get()->map(fn ($m) => LogRegistry::row($type, $m)),
            ])->setPaper('a4', 'landscape')->output()),
        };
    }

    /** Writes a report file; returns the number of data rows. CSV is written row by row (flat memory). */
    public function writeReport(array $report, string $format, string $path, string $disk): int
    {
        if ($format === 'pdf') {
            Storage::disk($disk)->put($path, $this->reportPdf($report)->output());

            return count($report['rows']);
        }
        if ($format === 'csv') {
            $tmp = fopen('php://temp/maxmemory:'.(2 * 1024 * 1024), 'w+'); // spills to a temp file above 2 MB
            $rows = $this->writeCsv($report, $tmp);
            rewind($tmp);
            Storage::disk($disk)->writeStream($path, $tmp);
            fclose($tmp);

            return $rows;
        }
        // shortcut: PhpSpreadsheet keeps the whole XLSX sheet in memory; rows are generated lazily but the file is not.
        // CSV is the format for very large ranges.
        $sheet = new ReportExport($report);
        Excel::store($sheet, $path, $disk, ExcelFormat::XLSX);

        return $sheet->rows;
    }

    /** Same layout as the XLSX sheet, one line at a time. Returns the number of data rows. */
    public function writeCsv(array $report, $stream): int
    {
        $sheet = new ReportExport($report);
        foreach ($sheet->generator() as $line) {
            fputcsv($stream, $line, ',', '"', '');
        }

        return $sheet->rows;
    }

    public function reportPdf(array $report)
    {
        return Pdf::loadView('exports.pdf', [
            'title' => $report['title'], 'generatedAt' => $report['generated_at'], 'filters' => $report['filters'],
            'columns' => $report['columns'], 'rows' => $report['rows'], 'totals' => $report['totals'],
        ])->setPaper('a4', 'landscape');
    }

    /**
     * Direct (small) report download: still logged like every export. Accepts run() reports and stream() reports
     * (pass $rowCount for those: a generator cannot be counted up front). CSV is streamed to the browser.
     */
    public function downloadReport(User $user, array $report, string $format, ?int $rowCount = null): Response
    {
        $this->log($user, 'report', [$report['type']], $report['raw_filters'], $format, $rowCount ?? count($report['rows']));
        ActivityLogger::access('report', null, 'exported:'.$report['type']);
        $name = ($report['filename'] ?? Str::slug($report['title']).'-'.now()->format('Ymd-His')).'.'.$format;

        $response = match ($format) {
            'pdf' => $this->reportPdf($report)->download($name),
            'csv' => response()->streamDownload(function () use ($report) {
                $out = fopen('php://output', 'w');
                $this->writeCsv($report, $out);
                fclose($out);
            }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']),
            default => Excel::download(new ($report['sheet'] ?? ReportExport::class)($report), $name, ExcelFormat::XLSX),
        };
        // The month Excel URL is the same every day: without this a browser / host cache replays yesterday's file.
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** A report opened as a print page (browser print): logged like a download, format "print". */
    public function logPrint(User $user, string $type, array $filters, int $rows): void
    {
        $this->log($user, 'report', [$type], $filters, 'print', $rows);
        ActivityLogger::access('report', null, 'printed:'.$type);
    }

    /** Only the requester, only while ready and not expired, and only if they still have the permission. */
    public function download(Export $export, User $user): Response
    {
        $allowed = $export->requested_by === $user->id && ($export->kind === 'report'
            ? $user->can('view-reports')
            : collect($export->log_types)->every(fn ($t) => LogRegistry::canAccess($user, $t)));
        abort_unless($allowed, 403);
        abort_unless($export->isDownloadable() && Storage::disk(config('attendance.exports.disk'))->exists($export->file_path), 410, 'This export expired. Create it again.');

        ActivityLogger::access('export', $export->id, 'downloaded');

        return Storage::disk(config('attendance.exports.disk'))->download(
            $export->file_path, Str::slug(config('app.name')).'-'.$export->kind.'-'.$export->id.'.'.$export->format);
    }

    /** Deletes expired export files (scheduled daily: exports:prune). */
    public function prune(): int
    {
        $expired = Export::whereIn('status', ['ready', 'failed'])->where('expires_at', '<', now())->get();
        foreach ($expired as $export) {
            if ($export->file_path) {
                Storage::disk(config('attendance.exports.disk'))->delete($export->file_path);
            }
            $export->update(['status' => 'expired', 'file_path' => null]);
        }

        return $expired->count();
    }

    private function log(?User $user, string $kind, array $types, array $filters, string $format, int $rows, ?int $exportId = null): void
    {
        ExportLog::create([
            'export_id' => $exportId, 'user_id' => $user?->id, 'kind' => $kind, 'log_types' => $types,
            'filters' => $filters ?: null, 'format' => $format, 'row_count' => $rows, 'created_at' => now(),
        ]);
    }
}

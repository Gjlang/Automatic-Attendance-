<?php

namespace App\Services;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Per-stage timings of one attendance scan (setting perf_timing_enabled, off by default), written to the "perf" log
 * channel and the Server-Timing header. Only durations, counts and SQL text with ? placeholders: never query bindings,
 * scores, coordinates, images or face codes.
 */
class PerfTimer
{
    /** Browser marks accepted from the hidden field client_timing (ms since the page opened). */
    public const CLIENT_MARKS = ['models_ready', 'tap', 'burst_done', 'face_done', 'submit'];

    /** @var array<string, float> */
    private array $stages = [];
    private int $queries = 0;
    private float $dbMs = 0.0;
    private float $slowestMs = 0.0;
    private ?string $slowestSql = null;
    private bool $listening = true;
    private int $started;

    public function __construct()
    {
        $this->started = hrtime(true);
        // shortcut: a DB listener cannot be removed, so it is switched off in finish(); fine for one scan per request.
        DB::listen(function (QueryExecuted $query) {
            if (! $this->listening) {
                return;
            }
            $this->queries++;
            $this->dbMs += $query->time;
            if ($query->time >= $this->slowestMs) {
                $this->slowestMs = $query->time;
                $this->slowestSql = substr($query->sql, 0, 200);
            }
        });
    }

    /** Runs $fn and adds its duration to $stage (a stage run twice, e.g. sanitize per frame, is summed). */
    public function time(string $stage, callable $fn): mixed
    {
        $start = hrtime(true);
        try {
            return $fn();
        } finally {
            $this->stages[$stage] = ($this->stages[$stage] ?? 0) + (hrtime(true) - $start) / 1e6;
        }
    }

    /** Stops counting, writes one log line for the attempt and returns the Server-Timing header value. */
    public function finish(int $attemptId, ?string $clientTiming): string
    {
        $this->listening = false;
        $round = fn (float $ms) => round($ms, 1);
        $total = $round((hrtime(true) - $this->started) / 1e6);
        $stages = array_map($round, $this->stages);

        Log::channel('perf')->info('attendance.timing', [
            'attempt_id' => $attemptId,
            'total_ms' => $total,
            'request_ms' => defined('LARAVEL_START') ? $round((microtime(true) - LARAVEL_START) * 1000) : null,
            'stages_ms' => $stages,
            'queries' => $this->queries,
            'db_ms' => $round($this->dbMs),
            'slowest_query_ms' => $round($this->slowestMs),
            'slowest_query' => $this->slowestSql,
            'client_ms' => self::clientMarks($clientTiming),
        ]);

        $parts = [];
        foreach ($stages as $stage => $ms) {
            $parts[] = "{$stage};dur={$ms}";
        }
        $parts[] = 'db;dur='.$round($this->dbMs).';desc="'.$this->queries.' queries"';
        $parts[] = "total;dur={$total}";

        return implode(', ', $parts);
    }

    /** Whitelisted browser marks as whole milliseconds; anything else in the field is dropped. */
    public static function clientMarks(?string $json): array
    {
        $data = json_decode((string) $json, true);
        if (! is_array($data)) {
            return [];
        }

        $marks = [];
        foreach (self::CLIENT_MARKS as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                $marks[$key] = max(0, min(86_400_000, (int) $data[$key]));
            }
        }

        return $marks;
    }
}

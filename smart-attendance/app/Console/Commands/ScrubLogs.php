<?php

namespace App\Console\Commands;

use App\Logging\RedactSensitiveData;
use Illuminate\Console\Command;

/**
 * Finds embedding-like number lists that older log redaction let through (storage/logs/*.log).
 * Dry run by default: prints counts per file, never the matched text. --apply backs each affected file up to
 * <file>.bak, then rewrites it with the current redaction.
 * shortcut: works line by line (memory-safe on big logs), so a vector split across lines is not found; Monolog writes
 * one line per record, so only hand-formatted multi-line dumps are missed.
 */
class ScrubLogs extends Command
{
    protected $signature = 'logs:scrub {--apply : Back up and rewrite affected files (default: dry run, report only)}';

    protected $description = 'Find (and with --apply, redact) leaked embedding vectors in storage/logs/*.log.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $failed = false;

        foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
            $found = $this->count($file);
            $status = $found === 0 ? 'clean' : ($apply ? $this->rewrite($file) : 'would redact');
            $failed = $failed || str_starts_with($status, 'skipped');
            $rows[] = [basename($file), $found, $status];
        }

        $this->table(['File', 'Leaked vectors', 'Action'], $rows);
        if (! $apply && collect($rows)->sum(1) > 0) {
            $this->warn('Dry run: nothing changed. Run with --apply to redact (a .bak copy of each file is kept).');
        }
        if ($apply && collect($rows)->contains(fn ($r) => $r[2] === 'redacted')) {
            $this->warn('The .bak files still contain the leaked data: check the redacted logs, then delete the .bak files.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function count(string $file): int
    {
        $total = 0;
        $in = fopen($file, 'r');
        while (($line = fgets($in)) !== false) {
            RedactSensitiveData::redactVectors($line, $n);
            $total += $n;
        }
        fclose($in);

        return $total;
    }

    private function rewrite(string $file): string
    {
        $backup = $file.'.bak';
        if (file_exists($backup)) {
            return 'skipped: '.basename($backup).' already exists'; // never overwrite an earlier backup
        }
        if (! copy($file, $backup)) {
            return 'skipped: backup failed';
        }

        $tmp = $file.'.scrub-tmp';
        $in = fopen($file, 'r');
        $out = fopen($tmp, 'w');
        while (($line = fgets($in)) !== false) {
            fwrite($out, RedactSensitiveData::redactText($line));
        }
        fclose($in);
        fclose($out);

        if (! rename($tmp, $file)) {
            @unlink($tmp);

            return 'skipped: rewrite failed (original untouched)';
        }

        return 'redacted';
    }
}

<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Monolog tap: biometric data, secrets and coordinates never reach laravel.log, whatever a developer passes.
 *  - context / extra keys that look sensitive are replaced by [redacted];
 *  - long number vectors (embeddings) and coordinate pairs ("3.1390123, 101.6869") in text are masked, vectors first;
 *  - number lists in context (8+ items, at least one float) are masked whatever their key.
 */
class RedactSensitiveData
{
    private const KEY_PATTERN = '/pass|secret|token|nonce|embedding|template|two_factor|recovery|selfie|frames|photo|image|gps|readings|coordinate|^lat(itude)?$|^lng$|^lon(gitude)?$|authorization|cookie/i';

    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(fn (LogRecord $record) => $record->with(
                message: self::redactText($record->message),
                context: self::redact($record->context),
                extra: self::redact($record->extra),
            ));
        }
    }

    private const NUMBER = '-?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?';

    /** A comma-separated list of numbers. "[coordinates]" is allowed so fragments left by older redaction still match. */
    private const NUMBER_LIST = '/(?:\[[ \t]*)?(?:'.self::NUMBER.'|\[coordinates\])(?:[ \t]*,[ \t]*(?:'.self::NUMBER.'|\[coordinates\]))+(?:[ \t]*\])?/';

    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::KEY_PATTERN, $key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::isVector($value) ? '[vector]' : self::redact($value);
            } elseif (is_string($value)) {
                $data[$key] = self::redactText($value);
            }
        }

        return $data;
    }

    public static function redactText(string $text): string
    {
        // Vectors (embeddings) first: the coordinate pattern would otherwise eat them in pairs and leave fragments.
        $text = self::redactVectors($text);

        return preg_replace('/-?\d{1,3}\.\d{4,}\s*,\s*-?\d{1,3}\.\d{4,}/', '[coordinates]', $text);
    }

    /**
     * Replaces embedding-like lists (8+ numbers, at least one float) by [vector]; $count = how many were replaced.
     * An old "[coordinates]" token stands for 2 numbers. Lists of whole numbers (ids) and short lists stay.
     */
    public static function redactVectors(string $text, ?int &$count = null): string
    {
        $count = 0;

        return preg_replace_callback(self::NUMBER_LIST, function (array $m) use (&$count) {
            $tokens = substr_count($m[0], '[coordinates]');
            $numbers = preg_match_all('/'.self::NUMBER.'/', str_replace('[coordinates]', '', $m[0]));
            if ($numbers + 2 * $tokens < 8 || ! preg_match('/\d\.\d|\d[eE]/', $m[0])) {
                return $m[0];
            }
            $count++;

            return '[vector]';
        }, $text);
    }

    /** A PHP list of 8+ numbers with at least one float, e.g. an embedding passed under an innocent key. */
    private static function isVector(array $value): bool
    {
        return count($value) >= 8 && array_is_list($value)
            && collect($value)->every(fn ($v) => is_int($v) || is_float($v))
            && collect($value)->contains(fn ($v) => is_float($v));
    }
}

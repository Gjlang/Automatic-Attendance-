<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Monolog tap: biometric data, secrets and coordinates never reach laravel.log, whatever a developer passes.
 *  - context / extra keys that look sensitive are replaced by [redacted];
 *  - coordinate pairs ("3.1390123, 101.6869") and long digit vectors in messages are masked.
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

    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::KEY_PATTERN, $key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            } elseif (is_string($value)) {
                $data[$key] = self::redactText($value);
            }
        }

        return $data;
    }

    public static function redactText(string $text): string
    {
        // "lat, lng" pairs with 4+ decimals, and lists of 8+ floats (embeddings).
        $text = preg_replace('/-?\d{1,3}\.\d{4,}\s*,\s*-?\d{1,3}\.\d{4,}/', '[coordinates]', $text);

        return preg_replace('/\[?\s*(-?\d+\.\d+\s*,\s*){7,}-?\d+\.\d+\s*\]?/', '[vector]', $text);
    }
}

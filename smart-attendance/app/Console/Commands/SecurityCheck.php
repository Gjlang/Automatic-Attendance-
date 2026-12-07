<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Go-live check of risky settings. Exit code 1 when something must be fixed. Run on the production server. */
class SecurityCheck extends Command
{
    protected $signature = 'attendance:security-check';

    protected $description = 'Check production security settings (debug, HTTPS, cookies, secrets, 2FA, demo accounts...).';

    public function handle(): int
    {
        $prod = app()->environment('production');
        $url = (string) config('app.url');
        $faceHttp = config('attendance.face.driver') === 'http';

        // [check, ok, what to change when it fails]
        $checks = [
            ['APP_ENV is production', $prod, 'APP_ENV=production'],
            ['APP_DEBUG is off', ! config('app.debug'), 'APP_DEBUG=false'],
            ['APP_KEY is set', (bool) config('app.key'), 'APP_KEY: run "php artisan key:generate" ONCE on a new install (never on a live one: it makes face templates unreadable)'],
            ['APP_URL uses https', str_starts_with($url, 'https://'), 'APP_URL=https://<your-domain>'],
            ['Session cookie is secure', (bool) config('session.secure'), 'SESSION_SECURE_COOKIE=true'],
            ['Session cookie is http-only', (bool) config('session.http_only'), 'SESSION_HTTP_ONLY=true'],
            ['Face driver is not "fake"', config('attendance.face.driver') !== 'fake', 'FACE_DRIVER=browser (shared hosting) or FACE_DRIVER=http (face-service on a VPS)'],
            ['Liveness driver is not "fake"', config('attendance.liveness.driver') !== 'fake', 'LIVENESS_DRIVER=http, with FACE_SERVICE_URL, FACE_SERVICE_SECRET and LIVENESS_MODEL_PATH set on the face service (README Phase 5)'],
            ['Face service secret is long (32+)', ! $faceHttp || strlen((string) config('attendance.face.http.secret')) >= 32, 'FACE_SERVICE_SECRET=<random 32+ characters, e.g. "openssl rand -hex 32">, same value on the face service'],
            ['Face service URL is internal or https', ! $faceHttp || preg_match('#^https://|^http://(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|localhost|[a-z0-9-]+:)#', (string) config('attendance.face.http.url')), 'FACE_SERVICE_URL=http://127.0.0.1:8001 (internal) or https://...'],
            ['TRUSTED_PROXIES is not "*"', config('app.trusted_proxies') !== '*', 'TRUSTED_PROXIES=<your proxy IPs, comma-separated> (or remove the line if there is no proxy)'],
            ['Queue is not "sync"', config('queue.default') !== 'sync', 'QUEUE_CONNECTION=database'],
            ['Mail is really sent (not log/array)', ! in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER=smtp, with MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD'],
            ['Log level is not debug', config('logging.channels.single.level') !== 'debug', 'LOG_LEVEL=warning'],
            ['No demo accounts (@example.com)', ! User::where('email', 'like', '%@example.com')->exists(), 'Not an .env key: deactivate or re-email the @example.com accounts in Admin > Employees'],
            ['No account still on a forced password change', ! User::where('must_change_password', true)->where('status', 'active')->exists(), 'Not an .env key: those users must log in and set a password, or deactivate them'],
        ];

        $this->table(['Check', 'Result', 'How to fix'], array_map(fn ($c) => [$c[0], $c[1] ? 'OK' : 'FIX', $c[1] ? '' : $c[2]], $checks));
        $failed = count(array_filter($checks, fn ($c) => ! $c[1]));
        if ($failed) {
            $this->error("{$failed} check(s) need fixing before go-live.");
            $this->line('After changing .env run: php artisan config:cache');
        } else {
            $this->info('All checks passed.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

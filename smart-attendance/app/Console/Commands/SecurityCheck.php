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

        $checks = [
            ['APP_ENV is production', $prod],
            ['APP_DEBUG is off', ! config('app.debug')],
            ['APP_KEY is set', (bool) config('app.key')],
            ['APP_URL uses https', str_starts_with($url, 'https://')],
            ['Session cookie is secure', (bool) config('session.secure')],
            ['Session cookie is http-only', (bool) config('session.http_only')],
            ['2FA required for admin roles', (bool) config('attendance.security.two_factor_required')],
            ['Face driver is not "fake"', config('attendance.face.driver') !== 'fake'],
            ['Liveness driver is not "fake"', config('attendance.liveness.driver') !== 'fake'],
            ['Face service secret is long (32+)', ! $faceHttp || strlen((string) config('attendance.face.http.secret')) >= 32],
            ['Face service URL is internal or https', ! $faceHttp || preg_match('#^https://|^http://(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|localhost|[a-z0-9-]+:)#', (string) config('attendance.face.http.url'))],
            ['TRUSTED_PROXIES is not "*"', config('app.trusted_proxies') !== '*'],
            ['Queue is not "sync"', config('queue.default') !== 'sync'],
            ['Mail is really sent (not log/array)', ! in_array(config('mail.default'), ['log', 'array'], true)],
            ['Log level is not debug', config('logging.channels.single.level') !== 'debug'],
            ['No demo accounts (@example.com)', ! User::where('email', 'like', '%@example.com')->exists()],
            ['No account still on a forced password change', ! User::where('must_change_password', true)->where('status', 'active')->exists()],
        ];

        $this->table(['Check', 'Result'], array_map(fn ($c) => [$c[0], $c[1] ? 'OK' : 'FIX'], $checks));
        $failed = count(array_filter($checks, fn ($c) => ! $c[1]));
        $failed ? $this->error("{$failed} check(s) need fixing before go-live.") : $this->info('All checks passed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

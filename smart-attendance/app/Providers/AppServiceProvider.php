<?php

namespace App\Providers;

use App\Models\SecurityLog;
use App\Models\User;
use App\Notifications\SystemAlert;
use App\Services\Face\FaceVerifier;
use App\Services\Face\FakeFaceVerifier;
use App\Services\Face\HttpFaceVerifier;
use App\Services\Face\ManagedFaceVerifier;
use App\Services\Liveness\FakeLivenessVerifier;
use App\Services\Liveness\HttpLivenessVerifier;
use App\Services\Liveness\LivenessVerifier;
use App\Services\Liveness\ManagedLivenessVerifier;
use App\Services\Location\GpsLocationVerifier;
use App\Services\Location\LocationVerifier;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // All settings rows in one query, once per request / queue job (scoped bindings are reset between jobs).
        $this->app->scoped(\App\Models\Setting::CACHE, fn () => \App\Models\Setting::pluck('value', 'key')->all());

        // Add 'nfc' / 'bluetooth' drivers here later; they implement the same LocationVerifier interface.
        $this->app->bind(LocationVerifier::class, fn () => match (config('attendance.location_driver')) {
            'gps' => new GpsLocationVerifier,
            default => throw new \InvalidArgumentException('Unknown location driver: '.config('attendance.location_driver')),
        });

        $this->app->bind(FaceVerifier::class, fn () => match (config('attendance.face.driver')) {
            'browser' => new \App\Services\Face\BrowserFaceVerifier,
            'fake' => new FakeFaceVerifier,
            'http' => new HttpFaceVerifier,
            'managed' => new ManagedFaceVerifier,
            default => throw new \InvalidArgumentException('Unknown face driver: '.config('attendance.face.driver')),
        });

        $this->app->bind(LivenessVerifier::class, fn () => match (config('attendance.liveness.driver')) {
            'fake' => new FakeLivenessVerifier,
            'http' => new HttpLivenessVerifier,
            'managed' => new ManagedLivenessVerifier,
            default => throw new \InvalidArgumentException('Unknown liveness driver: '.config('attendance.liveness.driver')),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The app's date formats, one place: "02 Dec 2026", "Wed 02 Dec 2026", "02 Dec 2026 08:52". Times alone stay ->format('H:i').
        foreach ([\Illuminate\Support\Carbon::class, \Carbon\CarbonImmutable::class] as $carbon) {
            $carbon::macro('uiDate', fn () => $this->format('d M Y'));
            $carbon::macro('uiDay', fn () => $this->format('D d M Y'));
            $carbon::macro('uiDateTime', fn () => $this->format('d M Y H:i'));
        }

        // Every job reads fresh settings, also under "queue:work --once" / sync, which skip the worker's scope reset.
        \Illuminate\Support\Facades\Queue::before(fn () => $this->app->forgetInstance(\App\Models\Setting::CACHE));

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Behind a tunnel / load balancer: trust its X-Forwarded-* headers so generated URLs use https.
        if ($proxies = config('app.trusted_proxies')) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Whole admin area: generous per user, stops scripted scraping of personal data.
        RateLimiter::for('admin', fn (Request $request) => Limit::perMinute(300)->by('admin:'.($request->user()?->id ?: $request->ip())));

        RateLimiter::for('attendance', function (Request $request) {
            $tooMany = fn (Request $request, array $headers) => response()->view('attendance.too-many', [
                'seconds' => $headers['Retry-After'] ?? 60,
            ], 429, $headers);

            return [
                Limit::perMinute(config('attendance.rate_limits.per_user_per_minute'))->by('user:'.$request->user()?->id)->response($tooMany),
                Limit::perMinute(config('attendance.rate_limits.per_ip_per_minute'))->by('ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Failed background job (export, face re-check...): alert Super Admins. Only the job name, no payload.
        Queue::failing(function (JobFailed $event) {
            Notification::send(User::permission('manage-settings')->active()->get(),
                new SystemAlert('Background job failed', 'Job '.$event->job->resolveName().' failed. See failed_jobs / `php artisan queue:failed`.'));
        });

        // Login and security log (never stores passwords: only the e-mail that was tried).
        Event::listen(Login::class, fn (Login $e) => SecurityLog::record('login', $e->user, details: ['remember' => $e->remember]));
        Event::listen(Failed::class, fn (Failed $e) => SecurityLog::record('login_failed', $e->user, $e->credentials['email'] ?? null));
        Event::listen(Logout::class, fn (Logout $e) => $e->user ? SecurityLog::record('logout', $e->user) : null);
        Event::listen(PasswordReset::class, fn (PasswordReset $e) => SecurityLog::record('password_reset', $e->user));
        Event::listen(Lockout::class, fn (Lockout $e) => SecurityLog::record('lockout', null, (string) $e->request->input('email')));

        // Profile change, reset and admin-set passwords: one flexible rule for every role. Only a minimum length
        // (Admin > Settings, never below 8); any characters, no complexity, reuse or breach (HTTP) checks.
        Password::defaults(fn () => Password::min(User::passwordMinLength()));
    }
}

<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        // "Remember me" (ticked by default): employees stay signed in on this device for up to 30 days (the cookie
        // expires then). HR Admin / Super Admin never get the cookie: their 12-hour sign-in and idle logout stay.
        $remember = $this->boolean('remember')
            && (bool) \App\Models\User::where('email', (string) $this->input('email'))->first()?->canStaySignedIn();
        Auth::guard('web')->setRememberDuration(\App\Models\User::REMEMBER_DAYS * 24 * 60);
        if (! Auth::attempt($this->only('email', 'password'), $remember)) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->lockoutKey(), config('attendance.security.lockout_minutes') * 60);

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // Deactivated employees keep their history but cannot sign in.
        if (! Auth::user()->isActive()) {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => 'This account is deactivated. Contact HR.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->lockoutKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        // Per email+IP throttle (5/min), plus an account lockout across all IPs after repeated failures.
        $key = collect([
            [$this->lockoutKey(), config('attendance.security.lockout_attempts')],
            [$this->throttleKey(), 5],
        ])->first(fn ($limit) => RateLimiter::tooManyAttempts($limit[0], $limit[1]))[0] ?? null;

        if (! $key) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function lockoutKey(): string
    {
        return 'login-lockout|'.Str::transliterate(Str::lower($this->string('email')));
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}

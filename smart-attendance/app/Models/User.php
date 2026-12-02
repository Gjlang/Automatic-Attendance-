<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use App\Rules\NotRecentlyUsedPassword;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    protected $fillable = [
        'name', 'email', 'password',
        'employee_id', 'department_id', 'work_schedule_id', 'position', 'status',
    ];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'face_registered_at' => 'datetime',
            'consent_accepted_at' => 'datetime',
            'legal_hold' => 'boolean',
            'biometric_delete_after' => 'datetime',
            'biometric_deleted_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Every password change: remember the hash (history), timestamp it, and clear a forced change
        // unless the same save sets the flag (seeded / admin-created accounts).
        static::saving(function (User $user) {
            // Leaver process: deactivation schedules deletion of face data; reactivation (before it ran) cancels it.
            if ($user->exists && $user->isDirty('status')) {
                $user->biometric_delete_after = $user->status === 'inactive'
                    ? now()->addDays((int) Setting::get('leaver_biometric_days'))
                    : null;
            }
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
                if (! $user->isDirty('must_change_password') && $user->exists) {
                    $user->must_change_password = false;
                }
            }
        });
        static::saved(function (User $user) {
            if ($user->wasChanged('password') || $user->wasRecentlyCreated) {
                $user->passwordHistories()->create(['password_hash' => $user->getAuthPassword(), 'created_at' => now()]);
                $keep = (int) config('attendance.security.password_history');
                $user->passwordHistories()->whereNotIn('id', $user->passwordHistories()->latest('id')->limit($keep)->pluck('id'))->delete();
            }
        });
    }

    public function passwordHistories(): HasMany
    {
        return $this->hasMany(PasswordHistory::class);
    }

    public function privacyRequests(): HasMany
    {
        return $this->hasMany(PrivacyRequest::class);
    }

    public function needsTwoFactor(): bool
    {
        return config('attendance.security.two_factor_required') && $this->hasAdminRole();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function workSchedule(): BelongsTo
    {
        return $this->belongsTo(WorkSchedule::class);
    }

    public function attendanceDays(): HasMany
    {
        return $this->hasMany(AttendanceDay::class);
    }

    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function scheduleHistory(): HasMany
    {
        return $this->hasMany(EmployeeSchedule::class);
    }

    public function faceProfiles(): HasMany
    {
        return $this->hasMany(FaceProfile::class);
    }

    public function activeFaceProfile(): ?FaceProfile
    {
        return $this->faceProfiles()->active()->latest('id')->first();
    }

    public function hasCurrentConsent(): bool
    {
        return $this->consent_accepted_at !== null && $this->consent_version === config('attendance.face.consent_version');
    }

    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class);
    }

    /**
     * Schedule in effect on $date: schedule history first, then the employee's own schedule, then the default.
     */
    public function schedule(?\DateTimeInterface $date = null): ?WorkSchedule
    {
        $date = ($date ? Carbon::instance($date) : today())->toDateString();

        $period = $this->scheduleHistory()
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->latest('effective_from')
            ->first();

        return $period?->workSchedule
            ?? $this->workSchedule
            ?? WorkSchedule::where('is_default', true)->first();
    }

    public function hasAdminRole(): bool
    {
        return $this->hasAnyRole(config('attendance.security.admin_roles'));
    }

    /** Admin roles need a longer password (config attendance.security). With $user, recent passwords are refused too. */
    public static function passwordRule(bool|string|null $adminOrRole, ?User $user = null): Password
    {
        $admin = is_string($adminOrRole)
            ? in_array($adminOrRole, config('attendance.security.admin_roles'), true)
            : (bool) $adminOrRole;

        $rule = Password::min(config($admin ? 'attendance.security.admin_password_min' : 'attendance.security.password_min'));

        return $user?->exists ? $rule->rules([new NotRecentlyUsedPassword($user)]) : $rule;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}

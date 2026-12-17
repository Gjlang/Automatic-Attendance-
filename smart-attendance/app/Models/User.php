<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name', 'email', 'password',
        'employee_id', 'department_id', 'work_schedule_id', 'position', 'status', 'annual_leave_days',
        'join_date', 'company',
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
            'archived_at' => 'datetime',
            'join_date' => 'date',
        ];
    }

    /**
     * First day this person can be expected at work in the app: the later of the join date and the day the account
     * was made (no check-ins exist before the account). Before it, a day is never "unpaid leave".
     */
    public function startDate(): string
    {
        return max((string) $this->join_date?->toDateString(), (string) $this->created_at?->toDateString());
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

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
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

    /** "EMP-001 - Aisha" for printed pages (just the name when there is no employee ID). */
    public function label(): string
    {
        return self::labelOf($this->employee_id, $this->name);
    }

    public static function labelOf(?string $employeeId, ?string $name): string
    {
        return trim((string) $employeeId) === '' ? (string) $name : trim($employeeId).' - '.$name;
    }

    /** Remember me: employees only, for this many days. HR Admin and Super Admin keep the 12-hour sign-in. */
    public const REMEMBER_DAYS = 30;

    public function canStaySignedIn(): bool
    {
        return $this->hasRole('Employee') && ! $this->hasAnyRole(['Super Admin', 'HR Admin']);
    }

    public function hasAdminRole(): bool
    {
        return $this->hasAnyRole(config('attendance.security.admin_roles'));
    }

    /** Minimum password length for every role (setting password_min_length, never below 8). */
    public static function passwordMinLength(): int
    {
        return max(8, (int) Setting::get('password_min_length'));
    }

    /** Active and not archived: archived employees cannot sign in, scan or borrow. */
    /**
     * Nobody approves, rejects, corrects or records their own attendance, corrections or leave: another HR Admin or
     * Super Admin must do it. (Loans have the same rule in LoanService, which also covers the email link.)
     */
    public function refuseOwn(int|string|null $ownerId, string $field, string $what): void
    {
        if ($ownerId !== null && (int) $ownerId === (int) $this->id) {
            throw ValidationException::withMessages([$field => "You cannot {$what} for yourself. Another HR Admin or Super Admin must do it."]);
        }
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->archived_at === null;
    }

    /** Same rule as isActive() for queries. */
    public function scopeActive($query)
    {
        return $query->where('status', 'active')->whereNull('archived_at');
    }
}

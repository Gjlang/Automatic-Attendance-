<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    protected $fillable = [
        'name', 'email', 'password',
        'employee_id', 'department_id', 'work_schedule_id', 'position', 'status',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'face_registered_at' => 'datetime',
            'consent_accepted_at' => 'datetime',
        ];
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

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}

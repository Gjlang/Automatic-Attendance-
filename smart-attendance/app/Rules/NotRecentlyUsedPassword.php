<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;

/** The new password must differ from the current one and the last N (attendance.security.password_history). */
class NotRecentlyUsedPassword implements ValidationRule
{
    public function __construct(private User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $hashes = $this->user->passwordHistories()->latest('id')->limit((int) config('attendance.security.password_history'))
            ->pluck('password_hash')->push($this->user->getAuthPassword());

        if ($hashes->filter()->contains(fn ($hash) => Hash::check((string) $value, $hash))) {
            $fail('Choose a password you have not used recently.');
        }
    }
}

<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * TOTP two-factor authentication (RFC 6238: 30 s steps, 6 digits, HMAC-SHA1), compatible with Google Authenticator,
 * Microsoft Authenticator, 1Password, Authy, etc. A code can be used once; recovery codes are stored hashed.
 */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function newSecret(): string
    {
        return $this->base32Encode(random_bytes(20));
    }

    public function otpauthUri(User $user, string $secret): string
    {
        $issuer = rawurlencode(config('app.name'));

        return "otpauth://totp/{$issuer}:".rawurlencode($user->email)."?secret={$secret}&issuer={$issuer}&digits=6&period=30";
    }

    public function code(string $secret, ?int $timestamp = null): string
    {
        return $this->hotp($secret, intdiv($timestamp ?? now()->getTimestamp(), 30));
    }

    /** Accepts the current step and one step either side (clock drift). A step can only be used once per user. */
    public function verify(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $now = intdiv(now()->getTimestamp(), 30);
        $lastUsed = (int) Cache::get($this->replayKey($user), -1);

        foreach ([0, -1, 1] as $offset) {
            $step = $now + $offset;
            if ($step > $lastUsed && hash_equals($this->hotp($secret, $step), $code)) {
                Cache::put($this->replayKey($user), $step, now()->addMinutes(5));

                return true;
            }
        }

        return false;
    }

    /** @return list<string> plain codes to show once; hashes are stored on the user. */
    public function newRecoveryCodes(User $user): array
    {
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => Hash::make($c), $codes)])->save();

        return $codes;
    }

    /** Uses (and removes) a recovery code. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $code = Str::upper(trim($code));
        $hashes = $user->two_factor_recovery_codes ?? [];

        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    private function hotp(string $secret, int $counter): string
    {
        $hash = hash_hmac('sha1', pack('N*', 0, $counter), $this->base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn ($chunk) => self::ALPHABET[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));
    }

    private function base32Decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($secret, '='))) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(fn ($byte) => chr(bindec($byte)), array_filter(str_split($bits, 8), fn ($b) => strlen($b) === 8)));
    }

    private function replayKey(User $user): string
    {
        return '2fa-last-step:'.$user->id;
    }
}

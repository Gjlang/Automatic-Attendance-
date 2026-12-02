<?php

namespace App\Http\Controllers;

use App\Models\SecurityLog;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/** Setup (scan QR, confirm a code, save recovery codes) and the login challenge. */
class TwoFactorController extends Controller
{
    public function setup(Request $request, TwoFactorService $tfa)
    {
        $user = $request->user();
        if ($user->two_factor_confirmed_at) {
            return redirect()->route('dashboard');
        }

        // The secret only becomes the user's after a correct code is entered.
        $secret = $request->session()->get('2fa_setup_secret') ?? $tfa->newSecret();
        $request->session()->put('2fa_setup_secret', $secret);

        return view('auth.two-factor-setup', [
            'qr' => QrCode::format('svg')->size(220)->margin(1)->generate($tfa->otpauthUri($user, $secret)),
            'secret' => trim(chunk_split($secret, 4, ' ')),
        ]);
    }

    public function confirm(Request $request, TwoFactorService $tfa)
    {
        $request->validate(['code' => ['required', 'string']]);
        $user = $request->user();
        $secret = (string) $request->session()->get('2fa_setup_secret');

        if (! $secret || ! $tfa->verify($user, $secret, $request->input('code'))) {
            return back()->withErrors(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
        }

        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $codes = $tfa->newRecoveryCodes($user);
        $request->session()->forget('2fa_setup_secret');
        $request->session()->put('two_factor_passed', true);
        SecurityLog::record('2fa_enabled', $user);

        return view('auth.two-factor-recovery', ['codes' => $codes]);
    }

    public function challenge(Request $request)
    {
        return $request->session()->get('two_factor_passed') ? redirect()->intended(route('dashboard')) : view('auth.two-factor-challenge');
    }

    public function verify(Request $request, TwoFactorService $tfa)
    {
        $request->validate(['code' => ['nullable', 'string'], 'recovery_code' => ['nullable', 'string']]);
        $user = $request->user();

        $ok = $request->filled('recovery_code')
            ? $tfa->useRecoveryCode($user, $request->input('recovery_code'))
            : $user->two_factor_secret && $tfa->verify($user, $user->two_factor_secret, (string) $request->input('code'));

        if (! $ok) {
            SecurityLog::record('2fa_failed', $user);

            return back()->withErrors(['code' => 'That code is not right.']);
        }

        $request->session()->regenerate();
        $request->session()->put('two_factor_passed', true);
        SecurityLog::record($request->filled('recovery_code') ? '2fa_recovery_code_used' : '2fa_passed', $user,
            details: $request->filled('recovery_code') ? ['codes_left' => count($user->two_factor_recovery_codes ?? [])] : []);

        return redirect()->intended(route('dashboard'));
    }
}

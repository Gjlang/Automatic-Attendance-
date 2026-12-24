<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceAttempt;
use App\Models\Kiosk;
use App\Models\Setting;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R27 Admin > Kiosks (HR Admin and Super Admin): pair the device in front of you as a kiosk, rename it, set its IP
 * list, revoke it, see recent kiosk scans. Super Admin switches "Kiosk scans verify automatically". Every change asks
 * for a reason and goes to the audit log.
 */
class KioskAdminController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        return view('admin.kiosks', [
            'kiosks' => Kiosk::with('pairedBy')->orderByRaw('revoked_at is not null')->orderBy('name')->get(),
            'activity' => AttendanceAttempt::with(['user', 'kiosk'])->whereNotNull('kiosk_id')->latest('id')->limit(50)->get(),
            'autoVerify' => (bool) Setting::get('kiosk_auto_verify'),
            'fakeLiveness' => config('attendance.liveness.driver') === 'fake',
            'myIp' => $request->ip(),
        ]);
    }

    /** "Make this device a kiosk": the browser in front of HR gets the kiosk cookie, then HR is signed out. */
    public function pair(Request $request)
    {
        $this->allow($request);
        $data = $this->validated($request);

        $token = Str::random(64);
        $kiosk = Kiosk::create(['name' => $data['name'], 'allowed_ips' => $data['allowed_ips'], 'token_hash' => hash('sha256', $token),
            'active' => true, 'paired_by' => $request->user()->id]);
        ActivityLogger::audit('kiosk.paired', $kiosk, null, ['name' => $kiosk->name, 'allowed_ips' => $kiosk->allowed_ips], $data['reason']);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Sent to /kiosk pages only (path), never readable by scripts (httpOnly). secure follows the site's scheme.
        return redirect('/kiosk')->withCookie(Cookie::make(Kiosk::COOKIE, $token, Kiosk::COOKIE_MINUTES, '/kiosk', null, null, true, false, 'lax'));
    }

    public function update(Request $request, Kiosk $kiosk)
    {
        $this->allow($request);
        abort_if($kiosk->revoked_at !== null, 404);
        $data = $this->validated($request);
        $old = ['name' => $kiosk->name, 'allowed_ips' => $kiosk->allowed_ips];
        $kiosk->update(['name' => $data['name'], 'allowed_ips' => $data['allowed_ips']]);
        ActivityLogger::audit('kiosk.updated', $kiosk, $old, ['name' => $kiosk->name, 'allowed_ips' => $kiosk->allowed_ips], $data['reason']);

        return back()->with('status', 'Kiosk "'.$kiosk->name.'" saved.');
    }

    public function revoke(Request $request, Kiosk $kiosk)
    {
        $this->allow($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
        abort_if($kiosk->revoked_at !== null, 404);
        $kiosk->update(['active' => false, 'revoked_at' => now()]);
        ActivityLogger::audit('kiosk.revoked', $kiosk, ['active' => true], ['active' => false], $reason);

        return back()->with('status', 'Kiosk "'.$kiosk->name.'" revoked: that device stops working at once.');
    }

    /** Super Admin only: pilot (OFF, every kiosk scan waits for HR) or automatic. */
    public function autoVerify(Request $request)
    {
        abort_unless($request->user()->hasRole('Super Admin'), 403);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $old = (bool) Setting::get('kiosk_auto_verify');
        Setting::put('kiosk_auto_verify', (bool) $data['enabled'], $request->user()->id);
        ActivityLogger::audit('settings.kiosk_auto_verify', null, ['kiosk_auto_verify' => $old], ['kiosk_auto_verify' => (bool) $data['enabled']], $data['reason']);

        return back()->with('status', $data['enabled'] ? 'Kiosk scans now verify automatically.' : 'Pilot mode: every kiosk scan waits for HR.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'allowed_ips' => ['nullable', 'string', 'max:500'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['reason.required' => 'Please give a reason (saved in the audit log).']);
        $ips = Kiosk::parseIps($data['allowed_ips'] ?? '');
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                throw ValidationException::withMessages(['allowed_ips' => "\"{$ip}\" is not an IP address."]);
            }
        }
        $data['allowed_ips'] = $ips ? implode(', ', $ips) : null;

        return $data;
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }
}

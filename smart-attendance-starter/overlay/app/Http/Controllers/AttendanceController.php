<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class AttendanceController extends Controller
{
    public function show(Request $request, AttendanceService $service)
    {
        $user = $this->employee($request);

        return view('attendance.show', [
            'state' => $service->state($user),
            'nonce' => $service->issueNonce(),
        ]);
    }

    public function store(Request $request, AttendanceService $service)
    {
        $user = $this->employee($request);

        $request->validate([
            'nonce' => ['required', 'string'],
            'action' => ['nullable', 'in:scan,update'],
            'confirm' => ['nullable', 'boolean'],
            'device_time' => ['nullable', 'string', 'max:64'],
        ]);

        $result = $service->submit($user, $request);

        if ($result['device_token']) {
            Cookie::queue(cookie(
                config('attendance.device_cookie'),
                $result['device_token'],
                config('attendance.device_cookie_minutes'),
                '/',
                null,
                null,   // secure: follows the request scheme
                true,   // httpOnly
                false,
                'lax'
            ));
        }

        return redirect()->route('attendance.show')->with('attendance_flash', [
            'kind' => $result['kind'],
            'message' => $result['message'],
        ]);
    }

    protected function employee(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isActive() && $user->can('use-attendance'), 403, 'Your account cannot use attendance.');

        return $user;
    }
}

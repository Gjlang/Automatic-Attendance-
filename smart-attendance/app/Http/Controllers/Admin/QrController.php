<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class QrController extends Controller
{
    /** Printable permanent office QR. It only contains the attendance URL, never a secret. */
    public function show(Request $request)
    {
        abort_unless($request->user()->can('manage-settings'), 403);

        $url = route('attendance.show');
        $svg = QrCode::format('svg')->size(320)->margin(1)->errorCorrection('H')->generate($url);

        return view('admin.qr', compact('url', 'svg'));
    }

    /** A4 poster for the entrance. */
    public function print(Request $request)
    {
        abort_unless($request->user()->can('manage-settings'), 403);

        $url = route('attendance.show');
        $svg = QrCode::format('svg')->size(480)->margin(1)->errorCorrection('H')->generate($url);

        return view('admin.qr-print', compact('url', 'svg'));
    }
}

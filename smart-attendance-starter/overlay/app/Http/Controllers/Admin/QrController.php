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
}

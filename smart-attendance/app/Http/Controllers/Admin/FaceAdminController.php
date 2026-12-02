<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FaceVerification;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Face\FaceRegistrationService;
use App\Services\Face\FaceServiceUnavailable;
use App\Services\Face\FaceVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class FaceAdminController extends Controller
{
    /** HR reset: mandatory reason, old profile kept as replaced, employee registers again. */
    public function reset(Request $request, User $employee, FaceRegistrationService $service)
    {
        abort_unless($request->user()->can('manage-employees'), 403);
        abort_if($employee->hasRole('Super Admin') && ! $request->user()->hasRole('Super Admin'), 403);

        $service->reset($employee, $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']);

        return back()->with('status', 'Face registration reset. Take a new face photo in this form before the next scan.');
    }

    /**
     * Attendance selfie. Needs a valid short-lived signature AND view-attendance-photos; every view is logged.
     * Links are made with URL::temporarySignedRoute (see employee edit page).
     */
    public function selfie(Request $request, FaceVerification $verification)
    {
        abort_unless($request->user()->can('view-attendance-photos'), 403);
        $disk = Storage::disk(config('attendance.face.disk'));
        abort_unless($verification->selfie_path && $disk->exists($verification->selfie_path), 404);

        ActivityLogger::access('attendance_photo', $verification->id, 'viewed');

        return response($disk->get($verification->selfie_path), 200, [
            'Content-Type' => $disk->mimeType($verification->selfie_path) ?: 'image/jpeg',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Disposition' => 'inline',
        ]);
    }

    /** Super Admin test tool: shows what the face service sees in an image. Never shows the embedding. */
    public function testForm(Request $request, FaceVerifier $faces)
    {
        abort_unless($request->user()->can('view-face-data'), 403);

        return view('admin.face-test', ['health' => $faces->health(), 'result' => null]);
    }

    public function test(Request $request, FaceVerifier $faces)
    {
        abort_unless($request->user()->can('view-face-data'), 403);
        $request->validate(['image' => ['required', 'image', 'max:'.config('attendance.face.max_upload_kb')]]);

        try {
            $embedding = $faces->embed($request->file('image')->getRealPath());
            $result = [
                'face_count' => $embedding->faceCount,
                'quality' => round($embedding->quality, 3),
                'model_version' => $embedding->modelVersion,
                'embedding_length' => count($embedding->embedding),
            ];
        } catch (FaceServiceUnavailable $e) {
            $result = ['error' => $e->getMessage()];
        }

        ActivityLogger::access('face_test_tool', null, 'used'); // the uploaded image is not stored

        return view('admin.face-test', ['health' => $faces->health(), 'result' => $result]);
    }
}

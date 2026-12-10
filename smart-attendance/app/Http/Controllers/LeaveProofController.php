<?php

namespace App\Http\Controllers;

use App\Models\Leave;
use App\Services\ActivityLogger;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Leave proof files from the private disk. Only the employee who asked, or someone who manages employees
 * (HR Admin, Super Admin), may open them; there is no public URL and no storage symlink.
 */
class LeaveProofController extends Controller
{
    public function show(Request $request, Leave $leave, int $index)
    {
        $user = $request->user();
        abort_unless((int) $leave->user_id === (int) $user->id || $user->can('manage-employees'), 403);
        $file = ($leave->attachments ?? [])[$index] ?? null;
        abort_unless($file && Storage::disk(LeaveService::PROOF_DISK)->exists($file['path']), 404);

        ActivityLogger::access('leave_proof', $leave->id, 'viewed:'.$index);

        // Stored type (checked at upload), shown inline; nosniff so the browser never guesses another type.
        return Storage::disk(LeaveService::PROOF_DISK)->response($file['path'], $file['name'], [
            'Content-Type' => $file['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }
}

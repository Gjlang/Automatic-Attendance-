<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\AttendanceRecord;
use App\Services\ActivityLogger;
use App\Services\ReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class ReviewController extends Controller
{
    public function index(Request $request, ReviewService $service)
    {
        abort_unless($request->user()->can('review-attendance'), 403);
        $request->validate([
            'status' => ['nullable', 'in:rejected,pending_verification,present_on_time,present_late,checked_out,early_departure'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $records = $service->queue($request->only('status', 'date', 'department_id', 'q'));
        ActivityLogger::access('review_queue', null, 'viewed');

        $canPhotos = $request->user()->can('view-attendance-photos');
        $photoUrls = $records->getCollection()->mapWithKeys(function ($r) use ($canPhotos) {
            $check = $r->attempt?->faceVerifications->firstWhere('selfie_path', '!=', null);

            return [$r->id => $canPhotos && $check
                ? URL::temporarySignedRoute('admin.face-photos.show', now()->addMinutes((int) config('attendance.face.photo_link_minutes')), ['verification' => $check->id])
                : null];
        });

        $departments = Department::orderBy('name')->get(['id', 'name']);

        return view('admin.review.index', compact('records', 'photoUrls', 'departments'));
    }

    /** Same decision and comment for every ticked record. Each record is decided (and audited) on its own. */
    public function bulk(Request $request, ReviewService $service)
    {
        abort_unless($request->user()->can('review-attendance'), 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            'decision' => ['required', 'in:approve,reject,retake'],
            // Approving is the obvious case: a comment is optional there. Reject / retake still need a reason.
            'comment' => ['required_unless:decision,approve', 'nullable', 'string', 'min:3', 'max:1000'],
        ], ['ids.required' => 'Tick at least one record.', 'comment.required_unless' => 'Write a comment to reject or ask for a retake.']);
        $data['comment'] ??= 'Approved in bulk';

        $done = $skipped = 0;
        foreach (AttendanceRecord::whereIn('id', $data['ids'])->get() as $record) {
            try {
                match ($data['decision']) {
                    'approve' => $service->approve($record, $data['comment'], $request->user()),
                    'reject' => $service->reject($record, $data['comment'], $request->user()),
                    'retake' => $service->retake($record, $data['comment'], $request->user()),
                };
                $done++;
            } catch (ValidationException) {
                $skipped++; // already reviewed by someone else in the meantime
            }
        }

        return back()->with('status', "{$done} record(s) updated.".($skipped ? " {$skipped} skipped (already reviewed, or your own scan)." : ''));
    }

    public function decide(Request $request, AttendanceRecord $record, string $decision, ReviewService $service)
    {
        abort_unless($request->user()->can('review-attendance'), 403);
        $comment = $request->validate(['comment' => ['required', 'string', 'min:3', 'max:1000']])['comment'];

        match ($decision) {
            'approve' => $service->approve($record, $comment, $request->user()),
            'reject' => $service->reject($record, $comment, $request->user()),
            'retake' => $service->retake($record, $comment, $request->user()),
        };

        return back()->with('status', 'Decision saved.');
    }
}

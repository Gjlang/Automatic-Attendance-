<?php

namespace App\Exports;

use App\Models\AttendanceAttempt;
use App\Models\User;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * An employee's own data (subject access). Pictures and the face template are never included: the template is
 * not readable data and photos are given by HR on request.
 */
class MyDataExport implements WithMultipleSheets
{
    public function __construct(private User $user) {}

    public function sheets(): array
    {
        $u = $this->user->loadMissing('department');
        $sheet = fn (string $title, array $rows) => new class($title, $rows) implements FromArray, WithTitle
        {
            public function __construct(private string $t, private array $r) {}

            public function array(): array
            {
                return array_map(fn ($row) => array_map([ReportExport::class, 'cell'], $row), $this->r); // formula-safe
            }

            public function title(): string
            {
                return $this->t;
            }
        };

        $attempts = AttendanceAttempt::with('gpsReadings')->where('user_id', $u->id)->orderBy('server_time')->get();

        return [
            $sheet('About me', [
                ['Generated', now()->toDateTimeString()], ['Name', $u->name], ['Email', $u->email], ['Employee ID', $u->employee_id],
                ['Department', $u->department?->name], ['Position', $u->position], ['Status', $u->status],
                ['Privacy notice accepted', (string) $u->consent_accepted_at], ['Notice version', $u->consent_version],
                ['Face registered', $u->face_registered_at ? 'yes, '.$u->face_registered_at : 'no'],
                ['Note', 'Your face template is stored encrypted and is not readable data, so it is not in this file. Ask HR for copies of photos.'],
            ]),
            $sheet('Attendance', array_merge([['Date', 'Check-in', 'Check-out', 'Minutes', 'Status', 'Note']],
                $u->attendanceDays()->orderBy('work_date')->get()->map(fn ($d) => [$d->work_date->toDateString(),
                    (string) $d->opened_at, (string) $d->closed_at, $d->total_minutes, $d->day_status, $d->note])->all())),
            $sheet('Verification', array_merge([['Time', 'Type', 'Result', 'GPS result', 'Distance m', 'Accuracy m', 'Latitude', 'Longitude',
                'Face result', 'Face score', 'Liveness result', 'Liveness score', 'Device']],
                $attempts->map(function ($a) {
                    $best = $a->gpsReadings->sortBy('accuracy_m')->first();

                    return [(string) $a->server_time, $a->type, $a->final_result, $a->location_result, $a->distance_m, $a->accuracy_m,
                        $best?->latitude, $best?->longitude, $a->face_result, $a->face_score, $a->liveness_result, $a->liveness_score, $a->user_agent];
                })->all())),
            $sheet('Leave', array_merge([['Type', 'From', 'To', 'Status']],
                $u->leaves()->orderBy('start_date')->get()->map(fn ($l) => [$l->type, $l->start_date->toDateString(), $l->end_date->toDateString(), $l->status])->all())),
            $sheet('Corrections', array_merge([['Date', 'Requested', 'Reason', 'Status', 'HR reply']],
                \App\Models\CorrectionRequest::where('user_id', $u->id)->orderBy('created_at')->get()
                    ->map(fn ($c) => [$c->work_date->toDateString(), json_encode($c->requested_change), $c->reason, $c->status, $c->decision_reason])->all())),
            $sheet('Privacy requests', array_merge([['Sent', 'Type', 'Details', 'Status', 'Due', 'Reply']],
                $u->privacyRequests()->orderBy('created_at')->get()
                    ->map(fn ($r) => [(string) $r->created_at, $r->type, $r->details, $r->status, $r->due_date->toDateString(), $r->response])->all())),
        ];
    }
}

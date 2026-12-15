<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\FaceVerification;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\SecurityLog;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\ActivityLogger;
use App\Services\EmployeeService;
use App\Services\Face\FaceRegistrationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        $employees = $this->filtered($request)->paginate(20)->withQueryString();

        return view('admin.employees.index', [
            'employees' => $employees,
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'roles' => Role::orderBy('name')->pluck('name'),
        ]);
    }

    /** The list as CSV, with the same filters and order as the page. */
    public function export(Request $request)
    {
        $this->allow($request);
        $rows = $this->filtered($request)->get();
        ActivityLogger::access('employees', null, 'exported');
        // A cell starting with = + - @ would run as a formula in Excel: prefix it.
        $cell = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($rows, $cell) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Employee ID', 'Name', 'Email', 'Department', 'Position', 'Role', 'Status']);
            foreach ($rows as $u) {
                fputcsv($out, array_map($cell, [$u->employee_id, $u->name, $u->email, $u->department?->name, $u->position,
                    $u->roles->pluck('name')->join(', '), $u->status]));
            }
            fclose($out);
        }, 'employees-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Deactivate / reactivate from the list (same audit and face-data timer as the edit form). */
    public function setStatus(Request $request, User $employee)
    {
        $this->allow($request);
        $this->guardSuperAdmin($request, $employee);
        abort_if($employee->is($request->user()), 403, 'You cannot deactivate your own account.');
        $data = $request->validate(['status' => ['required', 'in:active,inactive'], 'reason' => ['required', 'string', 'min:3', 'max:500']]);

        $old = $employee->status;
        $employee->update(['status' => $data['status']]);
        ActivityLogger::audit('employee.updated', $employee, ['status' => $old], ['status' => $data['status']], $data['reason']);

        return back()->with('status', $employee->name.($data['status'] === 'active' ? ' was reactivated.' : ' was deactivated.'));
    }

    private function filtered(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer'],
            'role' => ['nullable', Rule::in(Role::pluck('name')->all())],
            'status' => ['nullable', 'in:active,inactive'],
            'sort' => ['nullable', 'in:name,employee_id,department'],
            'dir' => ['nullable', 'in:asc,desc'],
        ]);
        $dir = $f['dir'] ?? 'asc';

        return User::with(['department', 'roles'])
            ->whereNull('archived_at')
            ->when($f['q'] ?? null, function ($query, $q) {
                $like = '%'.addcslashes($q, '%_\\').'%';
                $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('employee_id', 'like', $like));
            })
            ->when($f['department_id'] ?? null, fn ($q, $d) => $q->where('department_id', $d))
            ->when($f['role'] ?? null, fn ($q, $r) => $q->role($r))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when(($f['sort'] ?? 'name') === 'department',
                fn ($q) => $q->orderBy(Department::select('name')->whereColumn('departments.id', 'users.department_id'), $dir),
                fn ($q) => $q->orderBy($f['sort'] ?? 'name', $dir))
            ->orderBy('name');
    }

    public function create(Request $request)
    {
        $this->allow($request);

        return view('admin.employees.form', $this->formData(new User(['status' => 'active']), $request));
    }

    public function store(Request $request)
    {
        $this->allow($request);

        $data = $request->validate($this->rules($request));

        // One transaction: a face photo that cannot be used also undoes the new account.
        $user = DB::transaction(function () use ($data, $request) {
            $user = new User(collect($data)->except(['role', 'reason', 'face_photo', 'face_descriptor', 'face_count', 'face_score'])->all());
            $user->email_verified_at = now();
            $user->save();
            $user->syncRoles([$data['role']]);
            $this->registerFace($user, $request);

            return $user;
        });

        SecurityLog::record('account_created', $user, details: ['role' => $data['role'], 'by' => $request->user()->id]);
        ActivityLogger::audit('employee.created', $user, null, [
            'name' => $user->name, 'email' => $user->email, 'employee_id' => $user->employee_id, 'role' => $data['role'],
        ]);

        return redirect()->route('admin.employees.index')->with('status', 'Employee created.');
    }

    public function edit(Request $request, User $employee)
    {
        $this->allow($request);
        $this->guardSuperAdmin($request, $employee);

        return view('admin.employees.form', $this->formData($employee, $request));
    }

    public function update(Request $request, User $employee)
    {
        $this->allow($request);
        $this->guardSuperAdmin($request, $employee);

        $data = $request->validate($this->rules($request, $employee));

        $old = $employee->only(['name', 'email', 'employee_id', 'department_id', 'work_schedule_id', 'position', 'status', 'annual_leave_days']);
        $old['role'] = $employee->roles->pluck('name')->first();

        $fill = collect($data)->except(['role', 'password', 'reason', 'face_photo', 'face_descriptor', 'face_count', 'face_score'])->all();
        if (! empty($data['password'])) {
            $fill['password'] = $data['password'];
        }
        DB::transaction(function () use ($employee, $fill, $data, $request) {
            $employee->fill($fill)->save();
            // The leave board keeps entitlements per year: this year's row follows the employee form.
            if ($employee->wasChanged('annual_leave_days')) {
                \App\Models\LeaveEntitlement::where('user_id', $employee->id)->where('year', (int) now()->year)
                    ->update(['entitled_days' => $employee->annual_leave_days, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
            }
            if (! empty($data['password']) && ! $employee->is($request->user())) {
                // HR set a temporary password: the employee picks their own at the next sign-in (other devices are signed out).
                $employee->forceFill(['must_change_password' => true])->saveQuietly();
            }
            $employee->syncRoles([$data['role']]);
            $this->registerFace($employee, $request);
        });

        $new = $employee->only(array_keys($old));
        $new['role'] = $data['role'];

        ActivityLogger::audit('employee.updated', $employee, $old, $new, $request->input('reason'));
        if ($old['role'] !== $new['role']) {
            SecurityLog::record('role_changed', $employee, details: ['from' => $old['role'], 'to' => $new['role'], 'by' => $request->user()->id]);
        }

        return redirect()->route('admin.employees.index')->with('status', 'Employee updated.');
    }

    protected function rules(Request $request, ?User $employee = null): array
    {
        $roles = Role::pluck('name')->all();
        if (! $request->user()->hasRole('Super Admin')) {
            $roles = array_values(array_diff($roles, ['Super Admin']));
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($employee?->id)],
            'employee_id' => ['required', 'string', 'max:50', Rule::unique('users', 'employee_id')->ignore($employee?->id)],
            'department_id' => ['nullable', 'exists:departments,id'],
            'work_schedule_id' => ['nullable', 'exists:work_schedules,id'],
            'position' => ['nullable', 'string', 'max:255'],
            'annual_leave_days' => ['nullable', 'integer', 'between:0,365'],
            'status' => ['required', 'in:active,inactive'],
            'role' => ['required', Rule::in($roles)],
            'password' => [$employee ? 'nullable' : 'required', \Illuminate\Validation\Rules\Password::defaults()],
            // Taken by HR / Super Admin with the employee in front of the camera. Required for new accounts, optional on edit (replaces).
            'face_photo' => [$employee ? 'nullable' : 'required', 'image', 'mimes:jpeg,png,webp', 'max:'.config('attendance.face.max_upload_kb')],
            // Face code from the phone (browser face driver); its shape is checked again in BrowserFaceVerifier.
            'face_descriptor' => ['nullable', 'string', 'max:6000'],
            'face_count' => ['nullable', 'integer', 'between:0,20'],
            'face_score' => ['nullable', 'numeric', 'between:0,1'],
            // Deactivating or reactivating someone needs a reason for the audit log.
            'reason' => [Rule::requiredIf(fn () => $employee && $request->input('status') !== $employee->status), 'nullable', 'string', 'max:500'],
        ];
    }

    protected function formData(User $employee, Request $request): array
    {
        $roles = Role::orderBy('name')->pluck('name');
        if (! $request->user()->hasRole('Super Admin')) {
            $roles = $roles->reject(fn ($r) => $r === 'Super Admin')->values();
        }

        return [
            'employee' => $employee,
            'departments' => Department::orderBy('name')->get(),
            'schedules' => WorkSchedule::orderBy('name')->get(),
            'roles' => $roles,
            'currentRole' => $employee->exists ? $employee->roles->pluck('name')->first() : 'Employee',
            'lastDay' => $employee->exists
                ? $employee->attendanceDays()->with(['checkIn', 'checkOut'])->latest('opened_at')->first()
                : null,
            'devices' => $employee->exists ? $employee->trustedDevices()->latest('last_seen_at')->get() : collect(),
            'scheduleHistory' => $employee->exists
                ? $employee->scheduleHistory()->with('workSchedule')->latest('effective_from')->get()
                : collect(),
            'faceProfile' => $employee->exists ? $employee->activeFaceProfile() : null,
            'faceChecks' => $faceChecks = $employee->exists
                ? FaceVerification::whereHas('attempt', fn ($q) => $q->where('user_id', $employee->id))->latest('id')->limit(5)->get()
                : collect(),
            // Short-lived signed links, only for people allowed to see photos. Each view is access-logged.
            'photoUrls' => $request->user()->can('view-attendance-photos')
                ? $faceChecks->filter(fn ($f) => $f->selfie_path)->mapWithKeys(fn ($f) => [$f->id => URL::temporarySignedRoute(
                    'admin.face-photos.show', now()->addMinutes((int) config('attendance.face.photo_link_minutes')), ['verification' => $f->id])])
                : collect(),
        ];
    }

    public function revokeDevice(Request $request, User $employee, TrustedDevice $device, EmployeeService $service)
    {
        $this->allow($request);
        $this->guardSuperAdmin($request, $employee);
        abort_unless($device->user_id === $employee->id, 404);

        $service->revokeDevice($device, $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']);

        return back()->with('status', 'Device revoked. The employee will be flagged as using a new device next time.');
    }

    public function assignSchedule(Request $request, User $employee, EmployeeService $service)
    {
        $this->allow($request);
        $this->guardSuperAdmin($request, $employee);

        $data = $request->validate([
            'work_schedule_id' => ['required', 'exists:work_schedules,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $service->assignSchedule($employee, (int) $data['work_schedule_id'], $data['effective_from'], $data['effective_to'] ?? null, $data['reason']);

        return back()->with('status', 'Schedule period added.');
    }

    /**
     * Archive ("Delete") an employee who left. Super Admin only. Nothing is deleted: attendance, loans, leave and face data
     * stay; the account can no longer sign in, scan or borrow, and leaves lists, pickers and new reports.
     */
    public function confirmArchive(Request $request, User $employee)
    {
        $this->allowArchive($request);
        abort_if($employee->archived_at !== null, 404);

        return view('admin.employees.archive', ['employee' => $employee, 'blocker' => $this->archiveBlocker($request, $employee)]);
    }

    public function archive(Request $request, User $employee)
    {
        $this->allowArchive($request);
        abort_if($employee->archived_at !== null, 404);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        if ($blocker = $this->archiveBlocker($request, $employee)) {
            return back()->withErrors(['archive' => $blocker]);
        }

        $employee->forceFill(['archived_at' => now()])->save();
        ActivityLogger::audit('employee.archived', $employee, ['archived_at' => null],
            ['archived_at' => $employee->archived_at->toDateTimeString(), 'name' => $employee->name, 'email' => $employee->email], $reason);

        return redirect()->route('admin.employees.index')->with('status', $employee->name.' was archived. Their records are kept.');
    }

    public function archived(Request $request)
    {
        $this->allowArchive($request);

        return view('admin.employees.archived', [
            'employees' => User::with('department')->whereNotNull('archived_at')->orderByDesc('archived_at')->paginate(20),
        ]);
    }

    public function restore(Request $request, User $employee)
    {
        $this->allowArchive($request);
        abort_if($employee->archived_at === null, 404);

        $old = $employee->archived_at->toDateTimeString();
        $employee->forceFill(['archived_at' => null])->save();
        ActivityLogger::audit('employee.restored', $employee, ['archived_at' => $old], ['archived_at' => null]);

        return redirect()->route('admin.employees.archived')->with('status', $employee->name.' was restored.');
    }

    /** Why this employee cannot be archived now, or null. */
    protected function archiveBlocker(Request $request, User $employee): ?string
    {
        if ($employee->is($request->user())) {
            return 'You cannot archive your own account.';
        }
        if ($employee->hasRole('Super Admin')
            && ! User::role('Super Admin')->whereNull('archived_at')->whereKeyNot($employee->id)->exists()) {
            return $employee->name.' is the last Super Admin and cannot be archived.';
        }
        if (Loan::where('user_id', $employee->id)->whereIn('status', Loan::ACTIVE)->exists()
            || LoanRequest::where('user_id', $employee->id)->where('status', 'pending')->exists()) {
            return $employee->name.' has open loans or pending loan requests. Return the items or reject the requests '
                .'in Assets & Loans first.';
        }
        if (\App\Models\Leave::where('user_id', $employee->id)->where('status', 'pending')->exists()) {
            return $employee->name.' has pending leave requests. Approve or reject them in Leave records first.';
        }

        return null;
    }

    /** Archive and restore: Super Admin only (checked here, not only by hiding the button). */
    protected function allowArchive(Request $request): void
    {
        $this->allow($request);
        abort_unless($request->user()->hasRole('Super Admin'), 403);
    }

    /**
     * Registers the face photo from the form, replacing the current one if there is one.
     * The employee is present when HR takes the photo, so consent is recorded at the same time.
     */
    protected function registerFace(User $user, Request $request): void
    {
        if (! $request->hasFile('face_photo')) {
            return;
        }

        $faces = app(FaceRegistrationService::class);
        if (! $user->hasCurrentConsent()) {
            $faces->acceptConsent($user);
        }
        if ($user->activeFaceProfile()) {
            $faces->reset($user, 'Face photo replaced by '.$request->user()->name);
        }

        try {
            $faces->register($user, [$request->file('face_photo')]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['face_photo' => collect($e->errors())->flatten()->first()]);
        }
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }

    /** Only a Super Admin may edit a Super Admin account. */
    protected function guardSuperAdmin(Request $request, User $employee): void
    {
        abort_if($employee->hasRole('Super Admin') && ! $request->user()->hasRole('Super Admin'), 403);
    }
}

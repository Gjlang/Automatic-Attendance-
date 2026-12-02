<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        $employees = User::with(['department', 'roles'])
            ->when($request->query('q'), function ($query, $q) {
                $query->where(function ($w) use ($q) {
                    $w->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('employee_id', 'like', "%{$q}%");
                });
            })
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.employees.index', compact('employees'));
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

        $user = new User(collect($data)->except(['role'])->all());
        $user->email_verified_at = now();
        $user->save();
        $user->syncRoles([$data['role']]);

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

        $old = $employee->only(['name', 'email', 'employee_id', 'department_id', 'work_schedule_id', 'position', 'status']);
        $old['role'] = $employee->roles->pluck('name')->first();

        $fill = collect($data)->except(['role', 'password'])->all();
        if (! empty($data['password'])) {
            $fill['password'] = $data['password'];
        }
        $employee->fill($fill)->save();
        $employee->syncRoles([$data['role']]);

        $new = $employee->only(array_keys($old));
        $new['role'] = $data['role'];

        ActivityLogger::audit('employee.updated', $employee, $old, $new, $request->input('reason'));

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
            'status' => ['required', 'in:active,inactive'],
            'role' => ['required', Rule::in($roles)],
            'password' => [$employee ? 'nullable' : 'required', Password::min(8)],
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
        ];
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

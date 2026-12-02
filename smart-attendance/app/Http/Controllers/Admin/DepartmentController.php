<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

class DepartmentController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->can('manage-employees'), 403);

        return view('admin.departments', [
            'departments' => Department::withCount('users')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->can('manage-employees'), 403);

        $data = $request->validate(['name' => ['required', 'string', 'max:255', 'unique:departments,name']]);
        $department = Department::create($data);

        ActivityLogger::audit('department.created', $department, null, $data);

        return back()->with('status', 'Department added.');
    }
}

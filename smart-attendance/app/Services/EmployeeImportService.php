<?php

namespace App\Services;

use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

/**
 * Bulk employee import from CSV: preview (validate every row) then confirm (create the valid rows).
 * Columns: employee_id, name, email, role, department, position
 * Imported accounts get a random password; employees set their own with "Forgot password".
 */
class EmployeeImportService
{
    public const COLUMNS = ['employee_id', 'name', 'email', 'role', 'department', 'position'];

    public const MAX_ROWS = 1000;

    /** @return array{rows: list<array{line:int, data:array, errors:list<string>}>, header_error: ?string} */
    public function preview(string $path, User $actor): array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle) ?: [];
        $header = array_map(fn ($h) => Str::lower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);

        if (array_diff(['employee_id', 'name', 'email', 'role'], $header)) {
            fclose($handle);

            return ['rows' => [], 'header_error' => 'The first line must contain at least: employee_id, name, email, role.'];
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($handle)) !== false && count($rows) < self::MAX_ROWS) {
            $line++;
            if ($cells === [null]) {
                continue; // blank line
            }
            $data = [];
            foreach (self::COLUMNS as $col) {
                $i = array_search($col, $header, true);
                $data[$col] = $i === false ? null : (trim((string) ($cells[$i] ?? '')) ?: null);
            }
            $rows[] = ['line' => $line, 'data' => $data, 'errors' => []];
        }
        fclose($handle);

        return ['rows' => $this->validate($rows, $actor), 'header_error' => null];
    }

    /** Validates against the database and against duplicates inside the file. */
    public function validate(array $rows, User $actor): array
    {
        $roles = $this->assignableRoles($actor);
        $seenIds = $seenEmails = [];

        foreach ($rows as &$row) {
            $d = $row['data'];
            $v = Validator::make($d, [
                'employee_id' => ['required', 'string', 'max:50', Rule::unique('users', 'employee_id')],
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
                'role' => ['required', Rule::in($roles)],
                'department' => ['nullable', Rule::exists('departments', 'name')],
                'position' => ['nullable', 'string', 'max:255'],
            ], [
                'role.in' => 'Role must be one of: '.implode(', ', $roles).'.',
                'department.exists' => 'Department ":input" does not exist.',
                'employee_id.unique' => 'Employee ID already exists.',
                'email.unique' => 'Email already exists.',
            ]);

            $row['errors'] = $v->errors()->all();

            $id = Str::lower((string) $d['employee_id']);
            $email = Str::lower((string) $d['email']);
            if ($id !== '' && isset($seenIds[$id])) {
                $row['errors'][] = "Employee ID repeated in the file (line {$seenIds[$id]}).";
            }
            if ($email !== '' && isset($seenEmails[$email])) {
                $row['errors'][] = "Email repeated in the file (line {$seenEmails[$email]}).";
            }
            $seenIds[$id] ??= $row['line'];
            $seenEmails[$email] ??= $row['line'];
        }

        return $rows;
    }

    /** Creates every row. Callers pass rows from preview(); they are re-validated here so nothing stale slips in. */
    public function import(array $rows, User $actor): array
    {
        $rows = $this->validate($rows, $actor);
        $valid = array_values(array_filter($rows, fn ($r) => ! $r['errors']));
        // Case-insensitive, because MySQL's exists check is case-insensitive.
        $departments = Department::all()->mapWithKeys(fn ($dep) => [Str::lower($dep->name) => $dep->id]);

        DB::transaction(function () use ($valid, $departments) {
            foreach ($valid as $row) {
                $d = $row['data'];
                $user = new User([
                    'employee_id' => $d['employee_id'],
                    'name' => $d['name'],
                    'email' => $d['email'],
                    'position' => $d['position'],
                    'department_id' => $d['department'] ? $departments[Str::lower($d['department'])] : null,
                    'status' => 'active',
                    'password' => Str::random(40),
                ]);
                $user->email_verified_at = now();
                $user->save();
                $user->syncRoles([$d['role']]);

                ActivityLogger::audit('employee.created', $user, null, [
                    'name' => $user->name, 'email' => $user->email, 'employee_id' => $user->employee_id, 'role' => $d['role'],
                ], 'CSV import');
            }
        });

        return ['created' => count($valid), 'skipped' => count($rows) - count($valid)];
    }

    public function assignableRoles(User $actor): array
    {
        $roles = Role::pluck('name')->all();

        return $actor->hasRole('Super Admin') ? $roles : array_values(array_diff($roles, ['Super Admin']));
    }
}

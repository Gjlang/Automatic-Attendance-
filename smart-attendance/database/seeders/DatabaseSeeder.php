<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);

        $department = Department::firstOrCreate(['name' => 'General']);

        // ASSUMPTION: 09:00-18:00, Mon-Fri, 10 minutes grace. Change it in Admin > Work schedules.
        $schedule = WorkSchedule::firstOrCreate(
            ['name' => 'Office hours'],
            ['start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10, 'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]
        );

        // Demo accounts only for local development. On production use: php artisan attendance:make-admin
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $demo = [
            ['Super Admin', 'superadmin@example.com', 'EMP000', 'Super Admin'],
            ['HR Admin', 'hr@example.com', 'EMP001', 'HR Admin'],
            ['Manager', 'manager@example.com', 'EMP002', 'Management'],
            ['Demo Employee', 'employee@example.com', 'EMP003', 'Employee'],
        ];

        foreach ($demo as [$name, $email, $employeeId, $role]) {
            $user = User::firstOrNew(['email' => $email]);
            $user->fill([
                'name' => $name,
                'password' => 'password',
                'employee_id' => $employeeId,
                'department_id' => $department->id,
                'work_schedule_id' => $schedule->id,
                'status' => 'active',
            ]);
            $user->email_verified_at ??= now();
            $user->must_change_password = true; // known demo password: must be changed at first login
            $user->save();
            $user->syncRoles([$role]);
        }

        $this->call(DemoAttendanceSeeder::class);
    }
}

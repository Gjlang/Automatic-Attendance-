<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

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

        // Real admin accounts. Employees are added one by one by HR / Super Admin in Admin > Employees (with their face).
        // First run: the password is INITIAL_ADMIN_PASSWORD from .env, or a random one printed below.
        // Each person must change it at first login. Re-running the seeder never resets an existing password.
        $password = env('INITIAL_ADMIN_PASSWORD') ?: Str::password(14, symbols: false);
        $admins = [
            ['Annie', 'annie@bluedale.com.my', 'BD001', 'Super Admin'],
            ['Lyndon', 'lyndon@bluedale.com.my', 'BD002', 'Super Admin'],
            ['Chang', 'chang@bluedale.com.my', 'BD003', 'HR Admin'],
        ];

        foreach ($admins as [$name, $email, $employeeId, $role]) {
            $user = User::firstOrNew(['email' => $email]);
            if (! $user->exists) {
                $user->fill(['name' => $name, 'employee_id' => $employeeId, 'password' => $password, 'status' => 'active',
                    'department_id' => $department->id, 'work_schedule_id' => $schedule->id]);
                $user->email_verified_at = now();
                $user->must_change_password = true;
                $user->save();
                $this->command?->info("Created {$email} ({$role}) with password: {$password}");
            }
            $user->syncRoles([$role]);
        }

        $this->call(AssetSeeder::class);

        // Staff test account for asset loans (the admins above approve and manage assets). Never created in production.
        if (! app()->isProduction()) {
            $testers = [
                ['Staff Tester', 'staff@example.test', 'T002', ['Employee']],
            ];
            foreach ($testers as [$name, $email, $employeeId, $roles]) {
                $user = User::firstOrNew(['email' => $email]);
                if (! $user->exists) {
                    $user->fill(['name' => $name, 'employee_id' => $employeeId, 'password' => $password, 'status' => 'active',
                        'department_id' => $department->id, 'work_schedule_id' => $schedule->id]);
                    $user->email_verified_at = now();
                    $user->save();
                    $this->command?->info("Created {$email} (".implode(' + ', $roles).") with password: {$password}");
                }
                $user->syncRoles($roles);
            }
        }
    }
}

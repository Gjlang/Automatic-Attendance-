<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'use-attendance',
            'view-all-attendance',
            'correct-attendance',
            'review-attendance',
            'view-attendance-photos',
            'view-face-data',
            'export-logs',
            'manage-settings',
            'manage-employees',
            'view-reports',
            // Raw evidence on dashboards: GPS coordinates/distances, face and liveness scores. Not for Management.
            'view-verification-details',
            // Audit, access, login/security and export logs (view + export). Super Admin only.
            'export-sensitive-logs',
        ];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        // HR never gets view-face-data. view-attendance-photos only via the config toggle (attendance.hr_can_view_photos).
        $hr = ['use-attendance', 'view-all-attendance', 'correct-attendance', 'review-attendance', 'export-logs', 'manage-employees', 'view-reports', 'view-verification-details'];
        if (config('attendance.hr_can_view_photos')) {
            $hr[] = 'view-attendance-photos';
        }

        $map = [
            'Super Admin' => $permissions,
            'HR Admin' => $hr,
            'Management' => ['use-attendance', 'view-all-attendance', 'view-reports'],
            'Employee' => ['use-attendance'],
        ];

        foreach ($map as $role => $perms) {
            Role::findOrCreate($role, 'web')->syncPermissions($perms);
        }
    }
}

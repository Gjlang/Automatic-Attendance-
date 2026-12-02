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
        ];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $map = [
            'Super Admin' => $permissions,
            // HR does NOT get view-attendance-photos or view-face-data by default (decide with management).
            'HR Admin' => ['use-attendance', 'view-all-attendance', 'correct-attendance', 'review-attendance', 'export-logs', 'manage-employees', 'view-reports'],
            'Management' => ['use-attendance', 'view-all-attendance', 'view-reports'],
            'Employee' => ['use-attendance'],
        ];

        foreach ($map as $role => $perms) {
            Role::findOrCreate($role, 'web')->syncPermissions($perms);
        }
    }
}

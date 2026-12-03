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
            // Asset loans: approve/reject requests, return for others, loan history + dashboard (Super Admin + HR Admin).
            'approve-loans',
            // Asset loans: assets, categories, CSV import. Everyone can borrow; no permission needed.
            'manage-assets',
        ];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $map = [
            'Super Admin' => $permissions,
            'HR Admin' => $permissions, // same visibility as Super Admin
            'Management' => ['use-attendance', 'view-all-attendance', 'view-reports'],
            'Employee' => ['use-attendance'],
        ];

        foreach ($map as $role => $perms) {
            Role::findOrCreate($role, 'web')->syncPermissions($perms);
        }
    }
}

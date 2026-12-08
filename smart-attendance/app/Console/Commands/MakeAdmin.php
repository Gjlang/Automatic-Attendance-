<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class MakeAdmin extends Command
{
    protected $signature = 'attendance:make-admin {email} {name} {--password=}';

    protected $description = 'Create (or promote) a Super Admin account. Use this on production instead of the demo seeder.';

    public function handle(): int
    {
        if (! Role::where('name', 'Super Admin')->exists()) {
            $this->error('Roles are missing. Run: php artisan db:seed --class=RolePermissionSeeder');

            return self::FAILURE;
        }

        $min = User::passwordMinLength();
        $password = $this->option('password') ?: $this->secret("Password (min {$min} characters)");
        if (mb_strlen((string) $password) < $min) {
            $this->error("Password must be at least {$min} characters.");

            return self::FAILURE;
        }

        $user = User::firstOrNew(['email' => $this->argument('email')]);
        $user->name = $this->argument('name');
        $user->password = $password; // hashed by the model cast
        $user->status = 'active';
        $user->email_verified_at ??= now();
        $user->employee_id ??= 'ADMIN-'.str_pad((string) (User::count() + 1), 3, '0', STR_PAD_LEFT);
        $user->save();
        $user->syncRoles(['Super Admin']);

        $this->info("Super Admin ready: {$user->email}");

        return self::SUCCESS;
    }
}

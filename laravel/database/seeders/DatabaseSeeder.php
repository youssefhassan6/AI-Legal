<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // No fallback credentials, deliberately. This used to default to
        // admin@legal-sim.local / admin12345 — values committed to a public
        // repository, so every environment seeded without ADMIN_PASSWORD came up
        // with a known password and nothing said so. Failing loudly is the whole
        // point: a seeder that silently creates a compromised account is worse
        // than one that refuses to run.
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');

        $missing = [];

        if (blank($email)) {
            $missing[] = 'ADMIN_EMAIL';
        }

        if (blank($password)) {
            $missing[] = 'ADMIN_PASSWORD';
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'Cannot seed the administrator account: '.implode(' and ', $missing).
                ' '.(count($missing) === 1 ? 'is' : 'are').' not set. '.
                'Set them in laravel/.env and run this again. Generate a password with: '.
                'openssl rand -base64 24'
            );
        }

        $admin = User::updateOrCreate(
            ['email' => $email],
            [
                'name' => env('ADMIN_NAME', 'مدير المحاكاة'),
                'password' => Hash::make($password),
            ],
        );

        // is_admin is a guarded privilege flag, so set it explicitly.
        $admin->forceFill(['is_admin' => true])->save();
    }
}

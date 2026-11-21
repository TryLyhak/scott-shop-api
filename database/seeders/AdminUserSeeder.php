<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email    = config('shop.admin_email');
        $password = config('shop.admin_password');

        // Stop with a clear message if the .env values are missing
        if (! $email || ! $password) {
            $this->command->error('Set SHOP_ADMIN_EMAIL and SHOP_ADMIN_PASSWORD in .env first.');
            return;
        }

        // Create the admin, or update it if the email already exists.
        // The User model hashes the password automatically.
        $admin = User::updateOrCreate(
            ['email' => $email],
            [
                'name'              => config('shop.admin_name'),
                'password'          => $password,
                'email_verified_at' => now(),
                'is_active'         => true,
            ]
        );

        // Give the admin the super_admin role (does nothing if already given)
        $role = Role::where('name', 'super_admin')->firstOrFail();
        $admin->roles()->syncWithoutDetaching([$role->id]);
    }
}

<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $owner = User::firstOrCreate(
            ['email' => 'isatou@kingbaker.com'],
            [
                'account_id' => 1,
                'first_name' => 'Isatou',
                'last_name' => 'Demba',
                'password' => Hash::make('password'),
                'owner' => true,
                'role' => 'admin',
                'active' => true,
            ]
        );

        $accountant = User::firstOrCreate(
            ['email' => 'accountant@kingbaker.com'],
            [
                'account_id' => 1,
                'first_name' => 'Test',
                'last_name' => 'Accountant',
                'password' => Hash::make('password'),
                'owner' => false,
                'role' => 'accountant',
                'active' => true,
                'branch_id' => 1,
            ]
        );

        $accountantRole = Role::where('name', 'accountant')->first();
        if ($accountantRole) {
            $accountant->roles()->syncWithoutDetaching([$accountantRole->id]);
        }

        $owner->forceFill(['owner' => true, 'active' => true])->save();
    }
}

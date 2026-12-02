<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\User;
// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(CountriesSeeder::class);
        $this->call(UzbekistanRegionsSeeder::class);
        $this->call(RolesAndPermissionsSeeder::class);
        $this->call(PlansSeeder::class);
        $this->call(EducationSeeder::class);
        $this->call(AppSettingsSeeder::class);

        $email = trim((string) config('admin.bootstrap_superadmin.email'));
        $password = (string) config('admin.bootstrap_superadmin.password');

        if ($email === '' && $password === '') {
            return;
        }

        if ($email === '' || $password === '') {
            throw new \RuntimeException('SUPERADMIN_EMAIL and SUPERADMIN_PASSWORD must both be explicitly configured.');
        }

        $username = trim((string) config('admin.bootstrap_superadmin.username'));
        $user = User::query()->updateOrCreate([
            'email' => $email,
        ], [
            'name' => trim((string) config('admin.bootstrap_superadmin.name')) ?: 'Superadmin',
            'username' => $username !== '' ? $username : null,
            'locale' => 'uz',
            'registered_via' => 'email',
            'password' => Hash::make($password),
        ]);

        // Not fillable, and canAccessPanel() refuses an unverified admin, so mass
        // assignment would seed an account that cannot open the panel.
        $user->forceFill([
            'is_ban' => false,
            'is_verified' => true,
            'email_verified_at' => $user->email_verified_at ?: now(),
        ])->save();

        $user->syncRoles([config('admin.roles.superadmin')]);

        $user->profile()->updateOrCreate([], [
            'display_name' => $user->name,
            'country_id' => Country::query()->where('code', 'UZ')->value('id'),
        ]);
    }
}

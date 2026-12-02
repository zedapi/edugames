<?php

namespace Database\Factories;

use App\Support\AdminSupport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'registered_via' => 'email',
            'is_ban' => false,
            'is_verified' => false,
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function admin(): static
    {
        return $this
            ->afterCreating(function ($user): void {
                if (! AdminSupport::isReady()) {
                    return;
                }

                app(RolesAndPermissionsSeeder::class)->run();

                $role = Role::query()
                    ->where('name', config('admin.roles.admin'))
                    ->where('guard_name', 'web')
                    ->first();

                if ($role) {
                    $user->assignRole($role);
                }
            });
    }
}

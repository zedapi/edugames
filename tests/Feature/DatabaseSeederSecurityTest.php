<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not seed a default superadmin when bootstrap credentials are absent', function (): void {
    config()->set('admin.bootstrap_superadmin.email');
    config()->set('admin.bootstrap_superadmin.password');

    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(0);
});

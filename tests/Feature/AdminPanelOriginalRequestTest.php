<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the sidebar when a request claims to be a Livewire update without being one', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin, 'admin')
        ->withHeader('X-Livewire', '1')
        ->get('/admin/users?search=Blayzer')
        ->assertOk();
});

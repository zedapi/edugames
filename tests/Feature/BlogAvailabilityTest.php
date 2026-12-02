<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('returns 404 for blog routes when blog tables are not migrated yet', function () {
    Schema::shouldReceive('hasTable')->andReturn(false);

    $this->get('/uz/blog')->assertNotFound();
    $this->actingAs(User::factory()->admin()->create())
        ->get('/uz/dashboard/blog')
        ->assertNotFound();
});

it('keeps sitemap available when blog tables are not migrated yet', function () {
    Schema::shouldReceive('hasTable')->andReturn(false);

    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('content-type', 'application/xml');
});

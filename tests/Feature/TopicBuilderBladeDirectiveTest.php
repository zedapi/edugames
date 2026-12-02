<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the topic builder without leaking uncompiled blade directives', function (): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/uz/materials/topic/create');

    $response->assertOk();

    expect($response->getContent())
        ->not->toContain('@js(')
        ->not->toContain('@json(');
});

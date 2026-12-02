<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders keyboard shortcut definitions for public navigation without exposing private sections', function () {
    $this->get('/uz/pricing')
        ->assertOk()
        ->assertSee('keyboardShortcuts', false)
        ->assertSee('Klaviatura qisqa tugmalari')
        ->assertSee('g', false)
        ->assertSee('p', false)
        ->assertSee('Tariflar')
        ->assertDontSee('/uz/dashboard', false)
        ->assertDontSee('/uz/admin', false);
});

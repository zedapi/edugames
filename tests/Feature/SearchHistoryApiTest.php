<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function searchHistoryRequestHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/search',
    ];
}

it('stores and lists recent searches for the authenticated user', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Algebra quiz',
            'locale' => 'uz',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'recent_search_saved')
        ->assertJsonPath('data.0', 'Algebra quiz');

    $response = $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->getJson('/api/v1/me/search-history?locale=uz')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'recent_searches_listed')
        ->assertJsonPath('data.0', 'Algebra quiz');

    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store')
        ->toContain('max-age=0');
});

it('deduplicates recent searches and moves the latest query to the top', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Math game',
            'locale' => 'uz',
        ])
        ->assertOk();

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Science facts',
            'locale' => 'uz',
        ])
        ->assertOk();

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'math   game',
            'locale' => 'uz',
        ])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0', 'math game')
        ->assertJsonPath('data.1', 'Science facts');
});

it('deletes only the authenticated user recent search', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $otherUser = User::factory()->create(['locale' => 'uz']);

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Video lesson',
            'locale' => 'uz',
        ])
        ->assertOk();

    $this->actingAs($otherUser)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Video lesson',
            'locale' => 'uz',
        ])
        ->assertOk();

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->deleteJson('/api/v1/me/search-history?locale=uz&query=Video%20lesson')
        ->assertOk()
        ->assertJsonPath('code', 'recent_search_deleted')
        ->assertJsonCount(0, 'data');

    $this->actingAs($otherUser)
        ->withHeaders(searchHistoryRequestHeaders())
        ->getJson('/api/v1/me/search-history?locale=uz')
        ->assertOk()
        ->assertJsonPath('data.0', 'Video lesson');
});

it('rejects recent-search requests without trusted browser headers', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    $this->actingAs($user)
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Algebra quiz',
            'locale' => 'uz',
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'browser_context_required');
});

it('degrades safely when the recent-search table is not deployed yet', function () {
    $user = User::factory()->create(['locale' => 'uz']);

    Schema::dropIfExists('user_recent_searches');

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->postJson('/api/v1/me/search-history', [
            'query' => 'Algebra quiz',
            'locale' => 'uz',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'recent_search_saved')
        ->assertJsonPath('data', []);

    $this->actingAs($user)
        ->withHeaders(searchHistoryRequestHeaders())
        ->getJson('/api/v1/me/search-history?locale=uz')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'recent_searches_listed')
        ->assertJsonPath('data', []);
});

<?php

use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not return recipient search results until at least two characters are entered', function (): void {
    User::factory()->count(3)->create();

    expect(NotificationResource::recipientUserSearchResults('a'))->toBe([])
        ->and(NotificationResource::recipientUserSearchResults(' '))->toBe([]);
});

it('returns matching users through searchable recipient results', function (): void {
    $matchingUser = User::factory()->create([
        'name' => 'Alpha Teacher',
        'email' => 'alpha@example.com',
    ]);

    User::factory()->create([
        'name' => 'Beta Teacher',
        'email' => 'beta@example.com',
    ]);

    $results = NotificationResource::recipientUserSearchResults('al');

    expect($results)->toHaveKey($matchingUser->getKey())
        ->and($results[$matchingUser->getKey()])->toBe('Alpha Teacher - alpha@example.com');
});

it('resolves selected recipient labels by id and keeps the form async', function (): void {
    $user = User::factory()->create([
        'name' => 'Preview User',
        'email' => 'preview@example.com',
    ]);

    $formSource = file_get_contents(app_path('Filament/Resources/Notifications/Schemas/NotificationForm.php'));

    expect(NotificationResource::recipientUserOptionLabel($user->getKey()))->toBe('Preview User - preview@example.com')
        ->and($formSource)->toContain('->getSearchResultsUsing')
        ->toContain('->getOptionLabelUsing')
        ->toContain('->live(debounce: 500)')
        ->not->toContain('->preload()');
});

it('uses lightweight preview counts for notification audiences', function (): void {
    User::factory()->create(['is_verified' => true]);
    User::factory()->create(['is_verified' => true]);
    $selectedUser = User::factory()->create();

    expect(NotificationResource::recipientPreviewCount('verified'))->toBe(2)
        ->and(NotificationResource::recipientPreviewCount('user', $selectedUser->getKey()))->toBe(1);
});

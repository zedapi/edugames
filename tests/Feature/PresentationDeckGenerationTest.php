<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function presentationHeaders(array $overrides = []): array
{
    return array_filter([
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard',
        ...$overrides,
    ], fn (string $value): bool => $value !== '');
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function presentationUser(): User
{
    return User::factory()->create();
}

function deckEngine(): void
{
    require_once app_path('Services/Presentation/DeckEngine.php');
}

it('refuses a deck request that does not carry the browser header', function () {
    $response = $this->actingAs(presentationUser())->postJson(
        '/api/v1/presentation/deck',
        ['topic' => 'Fotosintez'],
        presentationHeaders(['X-Requested-With' => ''])
    );

    expect($response->status())->toBe(403);
});

it('reaches the controller once the browser header is sent', function () {
    config(['edugames.openai.topic_key' => null]);

    $response = $this->actingAs(presentationUser())->postJson(
        '/api/v1/presentation/deck',
        ['topic' => 'Fotosintez'],
        presentationHeaders()
    );

    expect($response->status())->toBe(422)
        ->and($response->json('success'))->toBeFalse()
        ->and($response->json('message'))->toBe(__('materials.errors.ai_not_configured'))
        ->and(\App\Models\AiMaterialAttempt::query()->count())->toBe(0);
});

it('maps a deck validation failure to 422 rather than 500', function () {
    $response = $this->actingAs(presentationUser())->postJson(
        '/api/v1/presentation/deck',
        ['topic' => '<b></b>'],
        presentationHeaders()
    );

    expect($response->status())->toBe(422)
        ->and($response->json('success'))->toBeFalse()
        ->and($response->json('message'))->toBe(__('materials.errors.unexpected'))
        ->and($response->json('message'))->not->toContain('topic is required');
});

it('keeps four options when the model answers with an option letter', function () {
    deckEngine();

    $options = [
        'Yashil barglarda yorugʻlik energiyasi yutiladi',
        'Ildiz orqali suv soʻriladi',
        'Poya orqali modda tashiladi',
        'Gul changlanishni taʼminlaydi',
    ];

    [$answer, , $repaired] = deck_repair_quiz_answer('B', null, $options);

    expect($repaired)->toBe($options)
        ->and($answer)->toBe($options[1]);
});

it('still repairs an answer that repeats an option word for word', function () {
    deckEngine();

    $options = ['Birinchi', 'Ikkinchi', 'Uchinchi', 'Toʻrtinchi'];

    [$answer, , $repaired] = deck_repair_quiz_answer('ikkinchi', null, $options);

    expect($repaired)->toBe($options)->and($answer)->toBe('Ikkinchi');
});

it('drops the options when the answer matches nothing at all', function () {
    deckEngine();

    [$answer, , $repaired] = deck_repair_quiz_answer('Z', null, ['Bir', 'Ikki', 'Uch', 'Tort']);

    expect($repaired)->toBeNull()->and($answer)->toBe('Z');
});

it('never asks the model for more output tokens than it can return', function () {
    deckEngine();

    expect(deck_max_tokens(20))->toBe(16384)
        ->and(deck_max_tokens(15))->toBe(12750)
        ->and(deck_max_tokens(8))->toBe(6800);
});

<?php

use App\Models\Plan;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Search\SearchDocumentIndexer;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    app(SearchDocumentIndexer::class)->indexStaticDocuments();
});

function quizSearchUrls(Tests\TestCase $test, string $locale): array
{
    $payload = $test->getJson('/api/search?type=games&locale='.$locale.'&q='.urlencode(__('games.online_quiz_title', [], $locale)))->assertOk()->json();

    return array_values(array_filter(array_column($payload['results'], 'url'), fn (string $url): bool => str_contains($url, 'online-quiz')));
}

it('answers a stored quiz document with the page the visitor can open', function (string $locale): void {
    expect(SearchDocument::query()->where('document_key', 'static_game:'.$locale.':online_quiz')->value('url'))->toBe("/{$locale}/games/online-quiz")
        ->and(quizSearchUrls($this, $locale))->toBe(["/{$locale}/games/online-quiz/live"]);

    $this->actingAs(User::factory()->create());

    expect(quizSearchUrls($this, $locale))->toBe(["/{$locale}/games/online-quiz"]);
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('lists no game that asks a guest to sign in', function (): void {
    $stored = SearchDocument::query()->where('searchable_type', 'static_game')->where('locale', 'uz')->pluck('title');

    expect($stored)->not->toBeEmpty();

    $checked = [];

    foreach ($stored as $title) {
        foreach ($this->getJson('/api/search?type=games&locale=uz&q='.urlencode($title))->assertOk()->json('results') as $result) {
            expect($this->get($result['url'])->getStatusCode())->toBe(200, $result['url'].' does not open for a guest');
            $checked[$result['url']] = true;
        }
    }

    expect($checked)->toHaveCount($stored->count());
});

it('suggests the quiz page the visitor can open when nothing is found', function (): void {
    $quiz = fn (): array => array_values(array_filter(
        array_column($this->getJson('/api/search?locale=uz&q='.str_repeat('z', 24))->assertOk()->json('suggestions'), 'url'),
        fn (string $url): bool => str_contains($url, 'online-quiz'),
    ));

    expect($quiz())->toBe(['/uz/games/online-quiz/live']);

    $this->actingAs(User::factory()->create());

    expect($quiz())->toBe(['/uz/games/online-quiz']);
});

it('offers the quiz page the visitor can open in the header search', function (): void {
    $quiz = function (): array {
        $html = view('components.header.global-search', ['id' => 'guest-destination-test'])->render();
        preg_match_all('#"url":"([^"]*online-quiz[^"]*)"#', str_replace(['\u0022', '\\'], ['"', ''], $html), $matches);

        return $matches[1];
    };

    expect($quiz())->toBe(['/uz/games/online-quiz/live']);

    $this->actingAs(User::factory()->create());

    expect($quiz())->toBe(['/uz/games/online-quiz']);
});

it('has a plan card behind the address of every personal plan document', function (bool $signedIn): void {
    $this->seed(PlansSeeder::class);

    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $plans = Plan::query()->where('is_public', true)->where('is_active', true)->where('is_team', false)->get();
    $plans->each(fn (Plan $plan) => app(SearchDocumentIndexer::class)->indexModel($plan));
    $documents = SearchDocument::query()->where('searchable_type', 'plan')->whereIn('searchable_id', $plans->modelKeys())->pluck('url');

    expect($documents)->toHaveCount($plans->count())->and($plans)->not->toBeEmpty();

    foreach (['/uz/pricing', '/uz'] as $page) {
        $html = (string) $this->get($page)->assertOk()->getContent();

        foreach ($documents as $url) {
            $anchor = (string) parse_url($url, PHP_URL_FRAGMENT);

            expect($anchor)->not->toBe('')
                ->and(substr_count($html, 'id="'.$anchor.'"'))->toBe(1, "{$page} has no single #{$anchor}");
        }
    }
})->with(['guest' => false, 'teacher' => true]);

it('gives a guest none of the private rows a member just found with the same words', function (): void {
    $member = User::factory()->create();

    foreach ([[SearchDocument::VISIBILITY_PUBLIC, null], [SearchDocument::VISIBILITY_OWNER, $member->getKey()]] as [$visibility, $ownerId]) {
        SearchDocument::query()->create([
            'document_key' => 'reader:'.$visibility, 'searchable_type' => 'tests', 'category' => 'materials',
            'visibility' => $visibility, 'owner_id' => $ownerId, 'status' => 'active',
            'title' => 'Zebrafish '.$visibility, 'url' => '/uz/materials/'.$visibility,
        ]);
    }

    $titles = fn (): array => array_column($this->getJson('/api/search?locale=uz&q=zebrafish')->assertOk()->json('results'), 'title');

    $this->actingAs($member);
    expect($titles())->toEqualCanonicalizing(['Zebrafish public', 'Zebrafish owner'])
        ->and(quizSearchUrls($this, 'uz'))->toBe(['/uz/games/online-quiz']);

    auth()->logout();
    expect($titles())->toBe(['Zebrafish public'])
        ->and(quizSearchUrls($this, 'uz'))->toBe(['/uz/games/online-quiz/live']);
});

it('opens the team panel from the team plan document', function (string $locale): void {
    $this->seed(PlansSeeder::class);
    config()->set('organizations.enabled', true);
    $team = Plan::query()->where('is_team', true)->firstOrFail();
    $team->forceFill(['is_public' => true, 'is_active' => true])->save();
    Cache::flush();
    app(SearchDocumentIndexer::class)->indexModel($team->refresh());

    $url = fn (): array => array_values(array_filter(
        array_column($this->getJson('/api/search?type=pricing&locale='.$locale.'&q='.urlencode($team->name))->assertOk()->json('results'), 'url'),
        fn (string $url): bool => str_contains($url, 'team'),
    ));

    expect($url())->toBe(["/{$locale}/pricing?for=team"]);
    expect((string) $this->get($url()[0])->assertOk()->getContent())->toContain("initialTab: 'team'");

    config()->set('organizations.enabled', false);
    Cache::flush();

    foreach ($url() as $address) {
        expect((string) $this->get($address)->assertOk()->getContent())->toContain('id="plan-premium"');
    }
})->with(['uz', 'ru']);

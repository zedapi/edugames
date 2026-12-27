<?php

use App\Models\BlogPost;
use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Reading\ReadingPassageText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function signInLinkTo(string $path): string
{
    return 'http://localhost/uz/games/continue/login?path='.rawurlencode($path);
}

function signInLinkPassage(): ReadingPassage
{
    $body = 'Kuz keldi bogda olmalar pishdi';

    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Kuz',
        'language' => 'uz',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
}

function signInLinkPost(): BlogPost
{
    return BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => User::factory()->create()->getKey(),
        'locale' => 'uz',
        'title' => 'Kirish posti',
        'slug' => 'kirish-posti',
        'excerpt' => 'Qisqacha',
        'content' => '<p>Matn</p>',
        'is_published' => true,
        'published_at' => now()->subHour(),
        'reading_time_minutes' => 1,
    ]);
}

/**
 * @return list<string>
 */
function signInAddresses(string $html): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $addresses = [];

    foreach ((new DOMXPath($document))->query("//main//a[contains(@href, '/login')] | //*[@data-game-result-window]//a[contains(@href, '/login')]") as $link) {
        assert($link instanceof DOMElement);
        $addresses[] = $link->getAttribute('href');
    }

    return array_values(array_unique($addresses));
}

it('returns a guest who signs in from a page to that page', function (string $kind): void {
    config(['edugames.game_online.public_rooms_enabled' => true]);
    $path = match ($kind) {
        'online game' => '/uz/games/online',
        'quiz' => '/uz/games/online-quiz/live',
        'reading catalogue' => '/uz/games/speed-reading',
        'reading passage' => '/uz/games/speed-reading/'.signInLinkPassage()->public_id,
        'blog post' => '/uz/blog/'.signInLinkPost()->slug,
    };

    $html = (string) $this->get($path)->assertOk()->getContent();

    expect(session()->has('url.intended'))->toBeFalse();

    $link = signInLinkTo($path);
    expect($html)->toContain('href="'.$link.'"');

    if (in_array($kind, ['online game', 'quiz'], true)) {
        expect($html)->toContain('loginUrl: '.json_encode($link, App\Support\Json::SCRIPT));
    }

    expect(array_diff(signInAddresses($html), [$link]))->toBe([]);

    $this->withHeader('Sec-Fetch-Site', 'same-origin')->get($link)->assertRedirect('http://localhost/uz/login');
    expect(session('url.intended'))->toBe('http://localhost'.$path);
})->with(['online game', 'quiz', 'reading catalogue', 'reading passage', 'blog post']);

it('keeps the plain sign-in link where the page address alone would lose more', function (string $page): void {
    $html = (string) $this->withHeader('Sec-Fetch-Site', 'same-origin')->get($page)->assertOk()->getContent();

    expect($html)->toContain('loginUrl: '.json_encode('http://localhost/uz/login', App\Support\Json::SCRIPT))
        ->and($html)->not->toContain('games/continue/login');

    if (str_contains($page, 'subject=')) {
        expect(session('url.intended'))->toBe('http://localhost'.$page);
    }
})->with([
    'a watched room' => ['/uz/games/online/watch?token=watch-token'],
    'a quiz subject chosen before signing in' => ['/uz/games/online-quiz/live?subject=7'],
    'a quiz room' => ['/uz/games/online-quiz/room'],
]);

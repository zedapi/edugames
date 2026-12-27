<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;

/*
 * The guest header carries the sign-in label, which is the widest string in the row and the
 * one that squeezed the burger, mark and search icon at 360px in Spanish. The signed-in row
 * is wider still, because it adds the notification bell beside the avatar, and that is the
 * row that overflowed at 320px. The browser spec measures both, so this case keeps the
 * markup it measures equal to the render.
 */
uses(RefreshDatabase::class);

function guestHeaderMarkingVite(): Vite
{
    return new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    };
}

function headerFixtureMarkup(string $html): string
{
    expect(preg_match('#<header\b.*?</header>#s', $html, $header))->toBe(1);

    $markup = str_replace(rtrim(url('/'), '/').'/', '/', $header[0]);

    // Per-render values the row prints but the geometry does not depend on: component ids, the
    // logout form's CSRF token, and the notification client's device row. Pinning the token
    // also keeps a live one out of a committed fixture.
    return (string) preg_replace(
        [
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/',
            '/(name="_token" value=")[^"]*(")/',
            '/(currentDeviceId[^:]{0,12}:)[0-9]+/',
            '/confirm-modal-[A-Za-z0-9]{6,}/',
        ],
        [
            '00000000-0000-0000-0000-000000000000',
            '${1}00000000000000000000000000000000000000${2}',
            '${1}0',
            'confirm-modal-0000000000',
        ],
        $markup
    );
}

it('keeps the guest and signed-in header fixtures equal to the rendered header', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(PlansSeeder::class);
    $this->swap(Vite::class, guestHeaderMarkingVite());

    // The signed-in row prints the browser-push state, which follows whether this environment
    // holds VAPID keys, so the fixture would differ between a developer machine and CI.
    config()->set('edugames.notifications.browser_push.vapid', [
        'subject' => 'mailto:fixture@example.test',
        'public_key' => null,
        'private_key' => null,
    ]);

    $entries = [];
    $headers = [];
    $signedIn = [];
    // The signed-in row prints the account's own name and initials, so the factory's random
    // values would make the fixture differ from the render on every run.
    $user = User::factory()->create([
        'name' => 'Fixture Account',
        'email' => 'fixture-account@example.test',
    ]);

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $html = $this->get('/'.$locale)->assertOk()->getContent();

        preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
        foreach ($markers[1] as $list) {
            $entries = array_merge($entries, explode(',', $list));
        }

        $headers[$locale] = headerFixtureMarkup($html);
        $this->assertGuest();
    }

    foreach (array_keys($headers) as $locale) {
        $signedIn[$locale] = headerFixtureMarkup(
            $this->actingAs($user)->get('/'.$locale)->assertOk()->getContent()
        );
    }

    expect($signedIn['uz'])->toContain('app-header__utility-actions');

    $rendered = [
        'entries' => array_values(array_unique($entries)),
        'headers' => $headers,
        'signedIn' => $signedIn,
    ];

    $path = base_path('tests/browser/support/home-guest-header.fixture.json');

    if (getenv('HOME_GUEST_HEADER_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});

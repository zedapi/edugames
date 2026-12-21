<?php

use App\Models\Referral;
use App\Models\User;
use App\Services\Referrals\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.referral.enabled', true);
});

function inviteMarkingVite(): Vite
{
    return new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    };
}

function inviteAttributes(string $html, string $tag): string
{
    preg_match('/<'.$tag.'([^>]*)>/', $html, $m);

    return trim(preg_replace('/\s+/', ' ', $m[1] ?? ''));
}

// Cut the page's own subtree out of the response. The surrounding document carries
// the app header, the notification payload and Livewire's injected assets, none of
// which this page owns and all of which differ between a developer machine and CI.
// A DOM round-trip cannot be used: libxml reorders attributes and serializes void
// elements differently between versions, so the fixture would depend on its writer.
function inviteMarkup(string $html): string
{
    $marker = strpos($html, 'class="dashboard-page"');

    if ($marker === false) {
        return '';
    }

    $start = strrpos(substr($html, 0, $marker), '<div');

    if ($start === false) {
        return '';
    }

    $depth = 0;
    $cursor = $start;
    $length = strlen($html);

    while ($cursor < $length) {
        $nextOpen = strpos($html, '<div', $cursor);
        $nextClose = strpos($html, '</div>', $cursor);

        if ($nextClose === false) {
            return '';
        }

        if ($nextOpen !== false && $nextOpen < $nextClose) {
            $depth++;
            $cursor = $nextOpen + 4;

            continue;
        }

        $depth--;
        $cursor = $nextClose + 6;

        if ($depth === 0) {
            return substr($html, $start, $cursor - $start);
        }
    }

    return '';
}

function inviteFixture(string $html): array
{
    preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
    $entries = array_merge(...array_map(static fn (string $list): array => explode(',', $list), $markers[1]));

    preg_match('/<meta name="viewport"[^>]*content="([^"]*)"/', $html, $viewport);

    $markup = inviteMarkup($html);
    $markup = str_replace(rtrim(url('/'), '/').'/', '/', $markup);
    $markup = preg_replace('/confirm-modal-[A-Za-z0-9]{10}/', 'confirm-modal-harness', $markup);
    $markup = preg_replace('/nonce="[^"]*"/', 'nonce="harness-nonce"', $markup);

    return [
        'entries' => array_values(array_unique($entries)),
        'viewport' => $viewport[1] ?? '',
        'html' => inviteAttributes($html, 'html'),
        'body' => inviteAttributes($html, 'body'),
        'markup' => $markup,
    ];
}

it('keeps the invite fixture equal to the rendered page in all five locales', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $referrer = User::factory()->create([
        'name' => 'Harness Teacher',
        'email' => 'harness.teacher@example.test',
        'email_verified_at' => now(),
    ]);

    // The code is minted at random, so the fixture is only stable once it is pinned.
    $referrer->forceFill(['referral_code' => 'HARNESS1'])->saveQuietly();
    expect(app(ReferralService::class)->codeFor($referrer->fresh()))->toBe('HARNESS1');
    $referrer = $referrer->fresh();

    // Two qualified and one pending, so both lists render rather than their empty states.
    $rows = User::factory()->count(3)->create()->values();
    Referral::query()->insert($rows->map(fn (User $u, int $i): array => [
        'referrer_user_id' => $referrer->getKey(),
        'invitee_user_id' => $u->getKey(),
        'code' => $referrer->referral_code,
        'status' => $i < 2 ? Referral::STATUS_QUALIFIED : Referral::STATUS_PENDING,
        'qualified_at' => $i < 2 ? '2026-12-20 09:00:00' : null,
        'created_at' => '2026-12-20 09:00:00',
        'updated_at' => '2026-12-20 09:00:00',
    ])->all());

    $this->swap(Vite::class, inviteMarkingVite());

    $rendered = [];

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        Cache::flush();

        $rendered[$locale] = inviteFixture(
            $this->actingAs($referrer)->get("/{$locale}/dashboard/invite")->assertOk()->getContent()
        );

        expect($rendered[$locale]['markup'])->not->toBe('')
            ->and($rendered[$locale]['markup'])->toContain('dashboard-page');
    }

    $path = base_path('tests/browser/support/referral-invite-pages.fixture.json');

    if (getenv('REFERRAL_INVITE_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});

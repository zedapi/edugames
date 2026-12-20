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

function inviteFixture(string $html): array
{
    preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
    $entries = array_merge(...array_map(static fn (string $list): array => explode(',', $list), $markers[1]));

    $html = str_replace(rtrim(url('/'), '/').'/', '/', $html);
    $html = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '00000000-0000-0000-0000-000000000000', $html);
    $html = preg_replace('/(<meta name="csrf-token" content=")[^"]*/', '$1harness-csrf-token', $html);
    $html = preg_replace('/(name="_token" value=")[^"]*/', '$1harness-csrf-token', $html);
    $html = preg_replace('/confirm-modal-[A-Za-z0-9]{10}/', 'confirm-modal-harness', $html);
    $html = preg_replace('/nonce="[^"]*"/', 'nonce="harness-nonce"', $html);
    $html = preg_replace('/(\\\\u0022serverEnabled\\\\u0022:)(?:true|false)/', '${1}false', $html);
    $html = preg_replace('/(\\\\u0022publicKey\\\\u0022:)(?:null|\\\\u0022[A-Za-z0-9_\\-]*\\\\u0022)/', '${1}null', $html);

    return [
        'entries' => array_values(array_unique($entries)),
        'html' => $html,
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

    // Two qualified and one pending, so both lists and both empty states are
    // exercised rather than only the empty page the owner first saw.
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
    }

    $path = base_path('tests/browser/support/referral-invite-pages.fixture.json');

    if (getenv('REFERRAL_INVITE_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});

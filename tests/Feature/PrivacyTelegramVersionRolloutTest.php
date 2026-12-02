<?php

use App\Enums\MailSendResult;
use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Legal\LegalDocumentRenderer;
use App\Support\LegalDocuments;
use App\Support\Localization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00'));

    publishLegalArchive(['offer', 'refund', 'terms', 'cookies']);

    $previous = ['en' => ['title' => 'Privacy Policy, 2026-09-19 text']];

    LegalDocumentVersion::query()->create([
        'document' => 'privacy',
        'version' => '2026-09-19',
        'effective_at' => Carbon::parse('2026-09-18'),
        'published_at' => Carbon::parse('2026-09-19'),
        'material_change' => false,
        'requires_reacceptance' => false,
        'change_summary' => null,
        'content' => $previous,
        'content_hash' => app(LegalDocumentRenderer::class)->hash($previous),
    ]);
});

function privacyRolloutRegistration(): mixed
{
    return test()->from('/uz/register')->post('/uz/register', [
        'name' => 'Telegram Notice',
        'username' => 'telegram_notice',
        'email' => 'telegram-notice@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
    ]);
}

it('names Telegram Messenger and OpenAI as section 6 items in every enabled locale at the bumped version', function (string $locale, string $telegram): void {
    expect(LegalDocuments::version('privacy'))->toBe('2026-10-10')
        ->and(strcmp('2026-10-10', '2026-09-19'))->toBeGreaterThan(0)
        ->and(Localization::enabledLocales())->toContain($locale);

    $section = trans('legal.pages.privacy.sections', [], $locale)[5] ?? [];
    $items = collect($section['items'] ?? []);

    expect($section['title'] ?? null)->toStartWith('6.')
        ->and($section['body'] ?? '')->not->toContain('Telegram')
        ->and($section['body'] ?? '')->not->toContain('OpenAI')
        ->and($items->filter(fn (string $item): bool => str_contains($item, 'Telegram Messenger'))->values()->all())
        ->toHaveCount(1)
        ->and($items->first(fn (string $item): bool => str_contains($item, 'Telegram Messenger')))->toContain($telegram)
        ->and($items->filter(fn (string $item): bool => str_contains($item, 'OpenAI'))->values()->all())->toHaveCount(1);
})->with([
    'en' => ['en', 'each notification sent to Telegram'],
    'uz' => ['uz', "Telegram'ga yuboriladigan har bir bildirishnomaning"],
    'ru' => ['ru', 'каждого уведомления, отправляемого в Telegram'],
    'de' => ['de', 'jeder an Telegram gesendeten Benachrichtigung'],
    'es' => ['es', 'cada notificación enviada a Telegram'],
]);

it('names the grade with the generator label in the Spanish OpenAI item', function (): void {
    $items = collect(trans('legal.pages.privacy.sections', [], 'es')[5]['items'] ?? []);

    expect($items->first(fn (string $item): bool => str_contains($item, 'OpenAI')))
        ->toContain('del grado')
        ->not->toContain('curso');
});

it('reports the bumped privacy version as pending until it is published, then seals registration against it', function (): void {
    $this->mock(AuthCodeMailService::class)->shouldReceive('sendTo')->andReturn(MailSendResult::Sent);

    expect(Artisan::call('legal:publish-version', ['--check' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('privacy 2026-10-10: would publish')
        ->toContain('1 document version(s) are not published');

    privacyRolloutRegistration()
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['registration' => __('auth.messages.registration_unavailable')]);

    expect(User::withTrashed()->where('email', 'telegram-notice@example.com')->exists())->toBeFalse();

    expect(Artisan::call('legal:publish-version', ['document' => 'privacy', '--apply' => true]))->toBe(0)
        ->and(Artisan::call('legal:publish-version', ['--check' => true]))->toBe(0);

    $published = LegalDocumentVersion::publishedVersion('privacy', '2026-10-10');

    expect($published)->not->toBeNull()
        ->and($published->material_change)->toBeFalse()
        ->and($published->requires_reacceptance)->toBeFalse()
        ->and($published->effective_at->toDateString())->toBe('2026-10-10');

    privacyRolloutRegistration()->assertRedirect('/uz/register/verify');

    $user = User::query()->where('email', 'telegram-notice@example.com')->firstOrFail();
    $privacy = UserConsent::query()->where('user_id', $user->getKey())->where('document', 'privacy')->firstOrFail();

    expect($privacy->version)->toBe('2026-10-10')
        ->and($privacy->content_hash)->toBe($published->content_hash);
});

it('asks no account holding the previous privacy version again while re-consent is frozen', function (): void {
    $user = User::factory()->create();
    $event = (string) Str::uuid();

    foreach (['offer' => LegalDocuments::version('offer'), 'terms' => LegalDocuments::version('terms'), 'privacy' => '2026-09-19'] as $document => $version) {
        UserConsent::query()->create([
            'user_id' => $user->getKey(),
            'document' => $document,
            'version' => $version,
            'consent_event_id' => $event,
            'accepted_at' => now()->subDays(10),
            'accepted_via' => 'registration',
            'locale' => 'uz',
        ]);
    }

    config()->set('legal.reconsent.enabled', true);
    config()->set('legal.reconsent.percentage', 100);
    config()->set('legal.reconsent.frozen', true);

    $this->actingAs($user)->get('/uz/dashboard')->assertOk();

    config()->set('legal.reconsent.frozen', false);

    $this->actingAs($user)->get('/uz/dashboard')->assertRedirect('/uz/legal-consent');
});

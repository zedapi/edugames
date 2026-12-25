<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Http::preventStrayRequests();
    activeLocalPaymentProviders();
});

/**
 * The rendered panel, not the template: what a buyer's browser receives is what decides
 * whether an amount the server never quoted can reach the screen. The dialog's markup is
 * fetched and its behaviour is pushed by the page that carries the dialog, so a buyer holds
 * both halves and so does this string.
 */
function campaignPanelHtml(): string
{
    $user = User::factory()->create();

    $fragment = test()->actingAs($user)
        ->get('/uz/checkout/panel')
        ->assertOk()
        ->getContent();

    $page = test()->actingAs($user)
        ->get('/uz/pricing')
        ->assertOk()
        ->getContent();

    return $fragment.$page;
}

it('renders every total behind the server-quote gate', function (): void {
    $html = campaignPanelHtml();

    expect(substr_count($html, 'formatMoney(totalAmount)'))->toBe(1)
        ->and(substr_count($html, '<span x-show="totalKnown" x-text="priceText(totalAmount)">'))->toBe(1)
        ->and(substr_count($html, 'x-show="totalKnown"'))->toBe(2)
        ->and($html)->toContain('get totalKnown()')
        ->and($html)->toContain('&& this.totalKnown');
});

it('keeps the answer it has when the hold request fails, and offers the request again', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('this.campaignErrorKey = requestedKey;')
        ->and($html)->toContain('get campaignRetryVisible()')
        ->and($html)->toContain('Chegirma narxini hozir olish imkoni')
        ->and($html)->toContain('@click="refreshCampaign()"');
});

it('offers the closed window back on the same block, through the restart endpoint', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('@click="restartCampaign()"')
        ->and($html)->toContain('Chegirmani qaytarish')
        ->and($html)->toContain('await this.refreshCampaign(config.holdRestartUrl);')
        ->and($html)->toContain('async restartCampaign()')
        ->and($html)->toContain('x-show="campaignLapsedVisible && !campaignRetryVisible"')
        ->and($html)->toContain('&& !this.restartingCampaign')
        ->and($html)->toContain('this.campaignRestoredKey === this.quoteKey')
        ->and($html)->toContain('Chegirma qaytdi');
});

it('never names an amount the server has not quoted on the action or the renewal notice', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('if (!this.totalKnown) return config.texts.payButton;')
        ->and($html)->toContain('if (!this.totalKnown) {')
        ->and($html)->toContain("return String(config.texts.autoRenewNotice || '').replace(':months', String(months));");
});

it('says the reduction could not be loaded even where the entry quote stands', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('return this.campaignErrorKey === this.quoteKey;')
        ->and($html)->not->toContain('this.campaignErrorKey === this.quoteKey && !this.campaignQuote');
});

it('gives the unknown total an accessible value, not a bare dash', function (): void {
    $html = campaignPanelHtml();

    expect(substr_count($html, '<span class="sr-only">Summa hozircha noma'))->toBe(2)
        ->and($html)->not->toContain('x-cloak aria-hidden="true">&mdash;');
});

/**
 * A gate wrapped around markup is a tag change, and a mismatched one leaks the tag itself as
 * text beside the amount. One closed the desktop total with `</span>/span>` and the mobile bar
 * with `</span>n></p>`, and no guard or suite run saw either. The page's own plan summary and
 * its mobile bar went with the retired checkout page, so the dialog's order total is the one
 * total left to close.
 */
it('closes the markup it wrapped around every total', function (): void {
    $html = campaignPanelHtml();

    foreach (['/span>', 'n></p>', 'span>&mdash;'] as $leak) {
        expect($html)->not->toContain('</span>'.$leak);
    }

    expect(substr_count($html, '&mdash;</span></span></span>'))->toBe(1)
        ->and(substr_count($html, '&mdash;</span></span></div>'))->toBe(0)
        ->and(substr_count($html, '&mdash;</span></span></p>'))->toBe(0);
});

/**
 * The saved-card rail charges on confirmation rather than redirecting, so it is the one submit
 * whose own buttons decide whether an unquoted amount can be acted on.
 */
it('holds the saved-card rail to the same gate as every other submit', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('@click="requestCard()" :disabled="cardLoading || restartingCampaign || !totalKnown"')
        ->and($html)->toContain('@click="verifyCard()" :disabled="cardLoading || restartingCampaign || smsCode.length < 4 || !totalKnown"')
        ->and(substr_count($html, 'this.cardError = config.texts.campaignUnavailable;'))->toBe(2);
});

it('leaves the countdown words in the accessible tree and hides only the digits', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('x-text="campaignCountdownParts[0]"')
        ->and($html)->toContain('<strong aria-hidden="true" x-text="campaignCountdown">')
        ->and($html)->not->toContain('aria-hidden="true" x-text="campaignCountdownLabel"');
});

it('announces the closed window through one live region that is always rendered', function (): void {
    $html = campaignPanelHtml();

    expect($html)->toContain('<p class="sr-only" aria-live="polite" x-text="campaignAnnouncement">')
        ->and($html)->toContain('get campaignAnnouncement()')
        ->and($html)->not->toContain('class="checkout-campaign__lapsed" aria-live="polite"');
});

it('keeps the campaign badge a badge, and its label above the contrast floor', function (): void {
    $css = file_get_contents(base_path('resources/css/materials.css'));
    preg_match('/\.checkout-campaign__pill \{(.*?)\}/s', (string) $css, $pill);

    expect($pill[1] ?? '')->toContain('justify-self: start')
        ->and($pill[1] ?? '')->toContain('var(--color-success-700)');
});

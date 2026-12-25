<?php

use App\Filament\Pages\AdminSettings as AdminSettingsPage;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Admin\AdminSettingsService;
use App\Services\Notifications\TelegramLinkService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function settingsPayload(array $overrides = []): array
{
    return array_replace_recursive(
        app(AdminSettingsService::class)->formData(),
        $overrides,
    );
}

function superadmin(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);

    $user = User::factory()->create();
    $user->assignRole(config('admin.roles.superadmin'));

    return $user->fresh();
}

it('stores the new setting groups and overrides config at runtime', function (): void {
    $actor = superadmin();

    app(AdminSettingsService::class)->save(settingsPayload([
        'analytics' => [
            'enabled' => true,
            'google_measurement_id' => 'G-ABCD123456',
            'yandex_metrika_id' => '98765432',
        ],
        'seo' => ['index' => true, 'theme_color' => '#123abc'],
        'contact' => ['public_email' => 'hello@edugames.uz', 'inbox_email' => 'inbox@edugames.uz'],
        'ai' => ['openai_model' => 'gpt-4o'],
        'payments' => ['default_provider' => 'click'],
    ]), $actor);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.analytics.enabled'))->toBeTrue()
        ->and(config('edugames.analytics.google_measurement_id'))->toBe('G-ABCD123456')
        ->and(config('edugames.seo.theme_color'))->toBe('#123abc')
        ->and(config('edugames.contact.inbox'))->toBe('inbox@edugames.uz')
        ->and(config('edugames.openai.model'))->toBe('gpt-4o')
        ->and(config('edugames.payments.defaults.provider'))->toBe('click');

    // Only the three analytics values that differ from the config-file default are
    // persisted; webvisor/clickmap stay unstored so the file default keeps applying.
    expect(AppSetting::query()->where('group', 'analytics')->pluck('key')->sort()->values()->all())
        ->toBe(['enabled', 'google_measurement_id', 'yandex_metrika_id']);
});

it('lets only superadmins change public registration availability and audits the value', function (): void {
    $actor = superadmin();

    expect(config('edugames.security.registration_enabled'))->toBeTrue();

    app(AdminSettingsService::class)->save(settingsPayload([
        'security' => ['registration_enabled' => false],
    ]), $actor);

    expect(config('edugames.security.registration_enabled'))->toBeFalse();

    $log = App\Models\AdminAuditLog::query()
        ->where('action', 'settings.updated')
        ->latest('id')
        ->firstOrFail();

    expect($log->before)->toMatchArray(['security.registration_enabled' => true])
        ->and($log->after)->toMatchArray(['security.registration_enabled' => false]);
});

it('lets a superadmin turn the team plans on and off from settings', function (): void {
    $actor = superadmin();

    expect(config('organizations.enabled'))->toBeFalse()
        ->and(App\Support\OrganizationSupport::isEnabled())->toBeFalse();

    app(AdminSettingsService::class)->save(settingsPayload([
        'security' => ['organizations_enabled' => true],
    ]), $actor);

    expect(config('organizations.enabled'))->toBeTrue()
        ->and(App\Support\OrganizationSupport::isEnabled())->toBeTrue()
        ->and(AppSetting::query()->where('group', 'security')->where('key', 'organizations_enabled')->exists())->toBeTrue();

    app(AdminSettingsService::class)->save(settingsPayload([
        'security' => ['organizations_enabled' => false],
    ]), $actor);

    expect(config('organizations.enabled'))->toBeFalse()
        ->and(App\Support\OrganizationSupport::isEnabled())->toBeFalse();
});

it('folds legacy game protection settings into the shared content protection flag', function (): void {
    AppSetting::query()->updateOrCreate(
        ['group' => 'security', 'key' => 'tug_of_war_security_enabled'],
        ['type' => 'bool', 'value' => '1', 'updated_by_id' => null],
    );

    Cache::flush();
    $service = app(AdminSettingsService::class);
    $service->applyRuntimeOverrides();

    expect($service->formData()['security']['frontend_enabled'])->toBeTrue()
        ->and(config('edugames.security.frontend_enabled'))->toBeTrue()
        ->and(config('edugames.games.tug_of_war.security_enabled'))->toBeTrue()
        ->and(config('edugames.games.free.security_enabled'))->toBeTrue();
});

it('ignores crafted team plan changes from non superadmin settings managers', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(config('admin.permissions.settings_manage'));

    app(AdminSettingsService::class)->save(settingsPayload([
        'security' => ['organizations_enabled' => true],
    ]), $actor);

    expect(config('organizations.enabled'))->toBeFalse()
        ->and(AppSetting::query()->where('group', 'security')->where('key', 'organizations_enabled')->exists())->toBeFalse();
});

it('ignores crafted public registration changes from non superadmin settings managers', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(config('admin.permissions.settings_manage'));

    app(AdminSettingsService::class)->save(settingsPayload([
        'security' => ['registration_enabled' => false],
    ]), $actor);

    expect(config('edugames.security.registration_enabled'))->toBeTrue()
        ->and(AppSetting::query()->where('group', 'security')->where('key', 'registration_enabled')->exists())->toBeFalse();
});

it('does not store a setting that only restates the config-file default', function (): void {
    $actor = superadmin();
    $default = (string) config('edugames.seo.theme_color');

    app(AdminSettingsService::class)->save(settingsPayload([
        'seo' => ['theme_color' => $default],
    ]), $actor);

    expect(AppSetting::query()->where('group', 'seo')->where('key', 'theme_color')->exists())->toBeFalse()
        ->and(config('edugames.seo.theme_color'))->toBe($default);
});

it('prunes only the settings that restate the config-file default', function (): void {
    $actor = superadmin();
    $service = app(AdminSettingsService::class);

    $service->save(settingsPayload([
        'analytics' => ['enabled' => true, 'google_measurement_id' => 'G-ABCD123456'],
    ]), $actor);

    Cache::flush();
    $service->applyRuntimeOverrides();

    // Force a redundant row to exist the way older saves used to create them.
    AppSetting::query()->create([
        'group' => 'seo',
        'key' => 'theme_color',
        'type' => 'string',
        'value' => config('edugames.seo.theme_color'),
    ]);

    Cache::flush();
    $service->applyRuntimeOverrides();

    // Rows that genuinely override their file default must never be reported.
    expect(array_keys($service->redundantSettings()))
        ->toContain('seo.theme_color')
        ->not->toContain('analytics.enabled')
        ->not->toContain('analytics.google_measurement_id');

    // Without --force the command only reports.
    $this->artisan('settings:prune')->assertSuccessful();
    expect(AppSetting::query()->where('key', 'theme_color')->exists())->toBeTrue();

    $this->artisan('settings:prune', ['--force' => true])->assertSuccessful();

    expect(AppSetting::query()->where('key', 'theme_color')->exists())->toBeFalse()
        ->and(AppSetting::query()->where('group', 'analytics')->count())->toBe(2);

    Cache::flush();
    $service->applyRuntimeOverrides();

    expect(config('edugames.analytics.google_measurement_id'))->toBe('G-ABCD123456');
});

it('applies the image limit to every upload ceiling it feeds', function (): void {
    $actor = superadmin();

    app(AdminSettingsService::class)->save(settingsPayload([
        'limits' => ['image_max_kb' => 2048],
    ]), $actor);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.media.photo_max_kb'))->toBe(2048)
        ->and(config('games.cover.max_kb'))->toBe(2048)
        ->and(config('games.questions.image_max_kb'))->toBe(2048)
        ->and(config('support.attachments.max_size_kb'))->toBe(2048);
});

it('rejects an image limit above the hard ceiling', function (): void {
    $actor = superadmin();

    expect(fn () => app(AdminSettingsService::class)->save(settingsPayload([
        'limits' => ['image_max_kb' => 999999],
    ]), $actor))->toThrow(ValidationException::class);

    expect(AppSetting::query()->where('group', 'limits')->exists())->toBeFalse();
});

it('rejects a malformed analytics id and an unknown payment provider', function (): void {
    $actor = superadmin();

    expect(fn () => app(AdminSettingsService::class)->save(settingsPayload([
        'analytics' => ['google_measurement_id' => 'not-an-id'],
    ]), $actor))->toThrow(ValidationException::class);

    expect(fn () => app(AdminSettingsService::class)->save(settingsPayload([
        'payments' => ['default_provider' => 'stripe'],
    ]), $actor))->toThrow(ValidationException::class);
});

it('imports the legacy env values once and never overwrites a stored setting', function (): void {
    // A value an operator already saved must survive the import.
    AppSetting::query()->create([
        'group' => 'analytics',
        'key' => 'google_measurement_id',
        'type' => 'string',
        'value' => 'G-KEEPME1234',
        'updated_by_id' => null,
    ]);

    $legacyEnv = [
        'YANDEX_METRIKA_ID' => '99998888',
        'UPLOAD_IMAGE_MAX_KB' => '4096',
        'GOOGLE_ANALYTICS_MEASUREMENT_ID' => 'G-FROMENV0001',
    ];

    $imported = app(AdminSettingsService::class)->importEnvDefaults($legacyEnv);

    expect($imported)->toContain('analytics.yandex_metrika_id', 'limits.image_max_kb')
        ->and($imported)->not->toContain('analytics.google_measurement_id');

    // Running it again imports nothing new.
    expect(app(AdminSettingsService::class)->importEnvDefaults($legacyEnv))->toBe([]);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.analytics.yandex_metrika_id'))->toBe('99998888')
        ->and(config('edugames.media.photo_max_kb'))->toBe(4096)
        ->and(config('games.cover.max_kb'))->toBe(4096)
        ->and(config('edugames.analytics.google_measurement_id'))->toBe('G-KEEPME1234');
});

it('keeps the settings page behind the settings_manage permission', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $path = '/'.config('admin.panel.path').'/settings';

    $this->actingAs(User::factory()->create(), 'admin')
        ->get($path)
        ->assertForbidden();

    $this->actingAs(superadmin(), 'admin')
        ->get($path)
        ->assertOk();
});

it('shows the team plan toggle to a superadmin and hides it from a settings manager', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $label = __('admin.settings.security.organizations_enabled');

    $this->actingAs(superadmin(), 'admin');
    Filament::setCurrentPanel('admin');
    Livewire::test(AdminSettingsPage::class)->assertSee($label, escape: false);

    $manager = User::factory()->create();
    $manager->givePermissionTo(config('admin.permissions.settings_manage'));

    $this->actingAs($manager->fresh(), 'admin');
    Livewire::test(AdminSettingsPage::class)->assertDontSee($label, escape: false);
});

it('stores Telegram credentials encrypted and never in plaintext', function (): void {
    $actor = superadmin();
    $token = '123456789:AAFakeBotTokenForTestingPurposes01234';
    $secret = str_repeat('w', 40);

    app(AdminSettingsService::class)->save(settingsPayload([
        'telegram' => [
            'enabled' => true,
            'bot_username' => '@EduGamesTestBot',
            'bot_token' => $token,
            'webhook_secret' => $secret,
        ],
    ]), $actor);

    $stored = DB::table('app_settings')->where('group', 'telegram')->pluck('value', 'key');

    expect($stored['bot_token'])->not->toContain($token)
        ->and($stored['webhook_secret'])->not->toContain($secret)
        ->and(Crypt::decryptString(json_decode($stored['bot_token'], true)))->toBe($token);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.notifications.telegram.bot_token'))->toBe($token)
        ->and(config('edugames.notifications.telegram.webhook_secret'))->toBe($secret)
        ->and(config('edugames.notifications.telegram.enabled'))->toBeTrue()
        ->and(app(TelegramLinkService::class)->isConfigured())->toBeTrue();
});

it('signals the queue workers once when a setting they read at boot changes', function (array $change): void {
    $actor = superadmin();
    app(AdminSettingsService::class)->applyRuntimeOverrides();
    $payload = settingsPayload($change);
    $signals = 0;
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$signals): void {
        $signals += (int) ($event->key === 'illuminate:queue:restart');
    });

    app(AdminSettingsService::class)->save($payload, $actor);

    expect(Cache::get('illuminate:queue:restart'))->toBeInt()
        ->and($signals)->toBe(1);

    app(AdminSettingsService::class)->save($payload, $actor);

    expect($signals)->toBe(1);
})->with([
    'telegram credentials' => [['telegram' => [
        'enabled' => true,
        'bot_username' => '@EduGamesTestBot',
        'bot_token' => '123456789:AAFakeBotTokenForTestingPurposes01234',
        'webhook_secret' => 'wwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwwww',
    ]]],
    'generation model' => [['ai' => ['openai_model' => 'gpt-4.1']]],
    'receipt link' => [['social' => ['telegram_url' => 'https://t.me/edugames_worker_signal']]],
]);

it('leaves the queue workers running when no setting they read at boot changes', function (): void {
    $actor = superadmin();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    app(AdminSettingsService::class)->save(settingsPayload([
        'seo' => ['theme_color' => '#123456'],
        'referral' => ['plus_days' => 17],
    ]), $actor);

    expect(config('edugames.referral.plus_days'))->toBe(17)
        ->and(Cache::get('illuminate:queue:restart'))->toBeNull();
});

it('keeps the saved settings when the worker signal fails', function (): void {
    $actor = superadmin();
    $payload = settingsPayload(['ai' => ['openai_model' => 'gpt-4.1']]);
    Artisan::shouldReceive('call')->once()->with('queue:restart')->andThrow(new RuntimeException('cache unavailable'));

    expect(app(AdminSettingsService::class)->save($payload, $actor))->toBeGreaterThan(0)
        ->and(DB::table('app_settings')->where('key', 'openai_model')->exists())->toBeTrue()
        ->and(config('edugames.openai.model'))->toBe('gpt-4.1');
});

it('redacts Telegram credentials from the settings audit trail', function (): void {
    $actor = superadmin();
    $token = '987654321:AAAnotherFakeBotTokenForTests98765432';

    app(AdminSettingsService::class)->save(settingsPayload([
        'telegram' => ['enabled' => true, 'bot_username' => '@EduGamesTestBot', 'bot_token' => $token, 'webhook_secret' => str_repeat('k', 40)],
    ]), $actor);

    $log = DB::table('admin_audit_logs')->where('action', 'settings.updated')->latest('id')->first();
    $encoded = json_encode($log);

    expect($encoded)->not->toContain($token)
        ->and($encoded)->toContain('telegram.bot_token');
});

it('never echoes a stored Telegram secret back into the form payload', function (): void {
    $actor = superadmin();
    $token = '123456789:AAFakeBotTokenForTestingPurposes01234';

    app(AdminSettingsService::class)->save(settingsPayload([
        'telegram' => ['enabled' => true, 'bot_username' => '@EduGamesTestBot', 'bot_token' => $token, 'webhook_secret' => str_repeat('k', 40)],
    ]), $actor);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    $form = app(AdminSettingsService::class)->formData();

    expect($form['telegram']['bot_token'])->toBe('')
        ->and($form['telegram']['bot_token_set'])->toBeTrue()
        ->and(json_encode($form))->not->toContain($token);
});

it('keeps the stored Telegram secret when the field is submitted blank', function (): void {
    $actor = superadmin();
    $token = '123456789:AAFakeBotTokenForTestingPurposes01234';
    $service = app(AdminSettingsService::class);

    $service->save(settingsPayload([
        'telegram' => ['enabled' => true, 'bot_username' => '@EduGamesTestBot', 'bot_token' => $token, 'webhook_secret' => str_repeat('k', 40)],
    ]), $actor);

    Cache::flush();
    $service->applyRuntimeOverrides();

    // A second save from the rendered form sends an empty secret field.
    $service->save(settingsPayload(['telegram' => ['bot_username' => '@RenamedBot', 'bot_token' => '']]), $actor);

    Cache::flush();
    $service->applyRuntimeOverrides();

    expect(config('edugames.notifications.telegram.bot_token'))->toBe($token)
        ->and(config('edugames.notifications.telegram.bot_username'))->toBe('@RenamedBot');
});

it('rejects a malformed Telegram bot token', function (): void {
    $actor = superadmin();

    expect(fn () => app(AdminSettingsService::class)->save(settingsPayload([
        'telegram' => ['enabled' => true, 'bot_token' => 'not-a-real-token'],
    ]), $actor))->toThrow(ValidationException::class);

    expect(fn () => app(AdminSettingsService::class)->save(settingsPayload([
        'telegram' => ['enabled' => true, 'webhook_secret' => 'too-short'],
    ]), $actor))->toThrow(ValidationException::class);
});

it('imports the legacy Telegram env values without storing them in plaintext', function (): void {
    $token = '555666777:AALegacyEnvBotTokenValueForTests1234';

    $imported = app(AdminSettingsService::class)->importEnvDefaults([
        'TELEGRAM_NOTIFICATIONS_ENABLED' => 'true',
        'TELEGRAM_BOT_USERNAME' => '@LegacyBot',
        'TELEGRAM_BOT_TOKEN' => $token,
        'TELEGRAM_WEBHOOK_SECRET' => str_repeat('L', 36),
    ]);

    expect($imported)->toContain('telegram.bot_token');

    $stored = DB::table('app_settings')->where('group', 'telegram')->where('key', 'bot_token')->value('value');
    expect($stored)->not->toContain($token);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.notifications.telegram.bot_token'))->toBe($token);
});

it('lets an admin pick the AI model on the settings page and stores only an allowlisted one', function (): void {
    $this->actingAs(superadmin(), 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(AdminSettingsPage::class)
        ->assertSee(__('admin.settings.ai.openai_model'), escape: false)
        ->set('data.ai.openai_model', 'gpt-6-luna')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(AdminSettingsService::class)->formData()['ai']['openai_model'])->toBe('gpt-6-luna')
        ->and(AppSetting::query()->where('group', 'ai')->where('key', 'openai_model')->exists())->toBeTrue();

    Livewire::test(AdminSettingsPage::class)
        ->set('data.ai.openai_model', 'gpt-5')
        ->call('save')
        ->assertHasErrors(['data.ai.openai_model']);

    expect(app(AdminSettingsService::class)->formData()['ai']['openai_model'])->toBe('gpt-6-luna');
});

it('ignores a crafted AI model change from a non superadmin settings manager', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(config('admin.permissions.settings_manage'));

    app(AdminSettingsService::class)->save(settingsPayload([
        'ai' => ['openai_model' => 'gpt-4.1'],
    ]), $actor);

    expect(app(AdminSettingsService::class)->formData()['ai']['openai_model'])->toBe('gpt-4o-mini')
        ->and(AppSetting::query()->where('group', 'ai')->where('key', 'openai_model')->exists())->toBeFalse();
});

it('ignores a crafted AI kill switch change from a non superadmin settings manager', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(config('admin.permissions.settings_manage'));

    app(AdminSettingsService::class)->save(settingsPayload([
        'ai' => ['generation_enabled' => false],
    ]), $actor);

    expect(app(AdminSettingsService::class)->formData()['ai']['generation_enabled'])->toBeTrue()
        ->and(AppSetting::query()->where('group', 'ai')->where('key', 'generation_enabled')->exists())->toBeFalse();
});

it('shows the AI kill switch only to a superadmin', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $label = __('admin.settings.ai.generation_enabled');

    $this->actingAs(superadmin(), 'admin');
    Filament::setCurrentPanel('admin');
    Livewire::test(AdminSettingsPage::class)->assertSee($label, escape: false);

    $manager = User::factory()->create();
    $manager->givePermissionTo(config('admin.permissions.settings_manage'));

    $this->actingAs($manager->fresh(), 'admin');
    Livewire::test(AdminSettingsPage::class)->assertDontSee($label, escape: false);
});

it('shows the AI model only to a superadmin', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $label = __('admin.settings.ai.openai_model');

    $this->actingAs(superadmin(), 'admin');
    Filament::setCurrentPanel('admin');
    Livewire::test(AdminSettingsPage::class)->assertSee($label, escape: false);

    $manager = User::factory()->create();
    $manager->givePermissionTo(config('admin.permissions.settings_manage'));

    $this->actingAs($manager->fresh(), 'admin');
    Livewire::test(AdminSettingsPage::class)->assertDontSee($label, escape: false);
});

it('ignores the retired games-per-page row, so the hub page size comes from config only', function () {
    config(['games.hub_per_page' => 24]);

    AppSetting::query()->create([
        'group' => 'content',
        'key' => 'games_per_page',
        'type' => 'int',
        'value' => 100,
    ]);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('games.hub_per_page'))->toBe(24);
});

it('skips a retired setting still named by a runtime map cached before the release', function () {
    config(['games.hub_per_page' => 24]);

    Cache::put('admin.settings.runtime_overrides.v4', ['content.games_per_page' => 100], 300);

    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('games.hub_per_page'))->toBe(24);
});

/**
 * SEC-04: the rail-order switch ships on, so its off position must be reachable without a
 * release. Registered beside `payments.default_provider`, it has to survive the whole seam -
 * `normalizePayload()`, the `app_settings` row, `applyRuntimeOverrides()` - or the panel
 * reports a save the checkout never sees.
 */
it('turns the country rail order off through the admin setting rather than a release', function (): void {
    $actor = superadmin();

    expect(config('edugames.payments.rail_order_by_country_enabled'))->toBeTrue();

    app(AdminSettingsService::class)->save(settingsPayload([
        'payments' => ['rail_order_by_country_enabled' => false],
    ]), $actor);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.payments.rail_order_by_country_enabled'))->toBeFalse()
        ->and(AppSetting::query()->where('group', 'payments')->pluck('key')->all())
        ->toBe(['rail_order_by_country_enabled']);
});

it('keeps the country rail order on for a payload that names no payments group', function (): void {
    $actor = superadmin();
    $payload = settingsPayload();
    unset($payload['payments']);

    app(AdminSettingsService::class)->save($payload, $actor);

    Cache::flush();
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.payments.rail_order_by_country_enabled'))->toBeTrue()
        ->and(AppSetting::query()->where('group', 'payments')->exists())->toBeFalse();
});

/**
 * SEC-25/UI-18: O-247 ships the country-priced pricing page behind this switch because
 * `release.sh` caches config, so a config-file flag could not be turned back off without a
 * release. The boundary is the save, not the form field: the row has to reach `app_settings`
 * and the resolved config has to move with it, in both directions.
 */
it('lets a superadmin turn the country-priced pricing page on and off from settings', function (): void {
    $actor = superadmin();

    expect(config('edugames.payments.defaults.country_priced_pricing_page_enabled'))->toBeFalse();

    app(AdminSettingsService::class)->save(settingsPayload([
        'payments' => ['country_priced_pricing_page_enabled' => true],
    ]), $actor);

    expect(App\Models\AdminAuditLog::query()->where('action', 'settings.updated')->latest('id')->firstOrFail()->after)
        ->toMatchArray(['payments.country_priced_pricing_page_enabled' => true])
        ->and(AppSetting::query()
            ->where('group', 'payments')
            ->where('key', 'country_priced_pricing_page_enabled')
            ->value('value'))->toBeTrue()
        ->and(config('edugames.payments.defaults.country_priced_pricing_page_enabled'))->toBeTrue()
        ->and(app(AdminSettingsService::class)->formData()['payments']['country_priced_pricing_page_enabled'])->toBeTrue();

    app(AdminSettingsService::class)->save(settingsPayload([
        'payments' => ['country_priced_pricing_page_enabled' => false],
    ]), $actor);

    expect(config('edugames.payments.defaults.country_priced_pricing_page_enabled'))->toBeFalse()
        ->and(app(AdminSettingsService::class)->formData()['payments']['country_priced_pricing_page_enabled'])->toBeFalse();
});

/**
 * SEC-26: the Payments tab is superadmin-only, and `visible()` is a UI guard, so the switch
 * joins the server-side floor its sibling already has.
 */
it('ignores a crafted country-priced pricing page change from a non superadmin settings manager', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->givePermissionTo(config('admin.permissions.settings_manage'));

    app(AdminSettingsService::class)->save(settingsPayload([
        'payments' => ['country_priced_pricing_page_enabled' => true],
    ]), $actor);

    expect(config('edugames.payments.defaults.country_priced_pricing_page_enabled'))->toBeFalse()
        ->and(AppSetting::query()
            ->where('group', 'payments')
            ->where('key', 'country_priced_pricing_page_enabled')
            ->exists())->toBeFalse();
});

/**
 * The mechanism behind SEC-25 was a second, hand-maintained key list: `normalizePayload()`
 * returns a fixed array and `changes()` iterates only that, so a definition missing from it
 * is registered, offered and readable yet unwritable. The two legacy security aliases are
 * read-only on purpose — they fold into `security.frontend_enabled` and the form never
 * offers them — so they are the only names this parity may exclude.
 */
it('keeps every writable setting definition reachable by a save', function (): void {
    $service = app(AdminSettingsService::class);
    $method = new ReflectionMethod($service, 'normalizePayload');
    $definitions = new ReflectionClassConstant($service, 'DEFINITIONS');

    $readOnly = ['security.tug_of_war_security_enabled', 'security.free_games_security_enabled'];
    $normalized = array_keys($method->invoke($service, $service->formData()));

    expect(array_values(array_diff(array_keys($definitions->getValue()), $readOnly, $normalized)))->toBe([]);
});

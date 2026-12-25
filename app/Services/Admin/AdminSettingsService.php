<?php

namespace App\Services\Admin;

use App\Models\AppSetting;
use App\Models\User;
use App\Support\UploadPolicy;
use Dotenv\Dotenv;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AdminSettingsService
{
    private const CACHE_KEY = 'admin.settings.runtime_overrides.v4';

    /**
     * Credential-grade settings. Stored encrypted, never sent back to the browser,
     * and redacted from the audit trail. Blank input means "keep the stored value"
     * so an admin saving the form cannot accidentally wipe a live credential.
     */
    public const TYPE_SECRET = 'secret';

    private const SECRET_PLACEHOLDER = '********';

    /**
     * Runtime-editable business values. Each entry overrides one or more config
     * paths on top of the file defaults. Infrastructure stays in .env; the only
     * credentials here are the Telegram bot pair, which an operator must be able
     * to rotate without a deploy (see TYPE_SECRET for the handling that requires).
     *
     * @var array<string, array{group: string, key: string, config: string|array<int, string>, type: string}>
     */
    private const DEFINITIONS = [
        'social.telegram_url' => [
            'group' => 'social',
            'key' => 'telegram_url',
            'config' => ['edugames.social_links.telegram.href', 'edugames.contact.telegram_url'],
            'type' => 'string',
        ],
        'social.instagram_url' => [
            'group' => 'social',
            'key' => 'instagram_url',
            'config' => 'edugames.social_links.instagram.href',
            'type' => 'string',
        ],
        'social.facebook_url' => [
            'group' => 'social',
            'key' => 'facebook_url',
            'config' => 'edugames.social_links.facebook.href',
            'type' => 'string',
        ],
        'social.youtube_url' => [
            'group' => 'social',
            'key' => 'youtube_url',
            'config' => 'edugames.social_links.youtube.href',
            'type' => 'string',
        ],
        'social.x_url' => [
            'group' => 'social',
            'key' => 'x_url',
            'config' => 'edugames.social_links.x.href',
            'type' => 'string',
        ],
        'security.frontend_enabled' => [
            'group' => 'security',
            'key' => 'frontend_enabled',
            'config' => 'edugames.security.frontend_enabled',
            'type' => 'bool',
        ],
        'security.registration_enabled' => [
            'group' => 'security',
            'key' => 'registration_enabled',
            'config' => 'edugames.security.registration_enabled',
            'type' => 'bool',
        ],
        'security.tug_of_war_security_enabled' => [
            'group' => 'security',
            'key' => 'tug_of_war_security_enabled',
            'config' => 'edugames.games.tug_of_war.security_enabled',
            'type' => 'bool',
        ],
        'security.free_games_security_enabled' => [
            'group' => 'security',
            'key' => 'free_games_security_enabled',
            'config' => 'edugames.games.free.security_enabled',
            'type' => 'bool',
        ],
        'security.organizations_enabled' => [
            'group' => 'security',
            'key' => 'organizations_enabled',
            'config' => 'organizations.enabled',
            'type' => 'bool',
        ],
        'referral.credits_worksheet' => [
            'group' => 'referral',
            'key' => 'credits_worksheet',
            'config' => 'edugames.referral.credits.worksheet',
            'type' => 'int',
        ],
        'referral.credits_math_crossword' => [
            'group' => 'referral',
            'key' => 'credits_math_crossword',
            'config' => 'edugames.referral.credits.math_crossword',
            'type' => 'int',
        ],
        'referral.credits_crossword' => [
            'group' => 'referral',
            'key' => 'credits_crossword',
            'config' => 'edugames.referral.credits.crossword',
            'type' => 'int',
        ],
        'referral.credits_topic' => [
            'group' => 'referral',
            'key' => 'credits_topic',
            'config' => 'edugames.referral.credits.topic',
            'type' => 'int',
        ],
        'referral.plus_interval' => [
            'group' => 'referral',
            'key' => 'plus_interval',
            'config' => 'edugames.referral.plus_interval',
            'type' => 'int',
        ],
        'referral.plus_days' => [
            'group' => 'referral',
            'key' => 'plus_days',
            'config' => 'edugames.referral.plus_days',
            'type' => 'int',
        ],
        'referral.invitee_credits' => [
            'group' => 'referral',
            'key' => 'invitee_credits',
            'config' => 'edugames.referral.invitee_credits',
            'type' => 'int',
        ],
        'referral.max_qualified_per_day' => [
            'group' => 'referral',
            'key' => 'max_qualified_per_day',
            'config' => 'edugames.referral.max_qualified_per_day',
            'type' => 'int',
        ],
        'referral.max_qualified_total' => [
            'group' => 'referral',
            'key' => 'max_qualified_total',
            'config' => 'edugames.referral.max_qualified_total',
            'type' => 'int',
        ],
        'devices.session_lifetime' => [
            'group' => 'devices',
            'key' => 'session_lifetime',
            'config' => 'session.lifetime',
            'type' => 'int',
        ],
        'devices.expire_on_close' => [
            'group' => 'devices',
            'key' => 'expire_on_close',
            'config' => 'session.expire_on_close',
            'type' => 'bool',
        ],
        'analytics.enabled' => [
            'group' => 'analytics',
            'key' => 'enabled',
            'config' => 'edugames.analytics.enabled',
            'type' => 'bool',
        ],
        'analytics.google_measurement_id' => [
            'group' => 'analytics',
            'key' => 'google_measurement_id',
            'config' => 'edugames.analytics.google_measurement_id',
            'type' => 'string',
        ],
        'analytics.yandex_metrika_id' => [
            'group' => 'analytics',
            'key' => 'yandex_metrika_id',
            'config' => 'edugames.analytics.yandex_metrika_id',
            'type' => 'string',
        ],
        'analytics.yandex_webvisor' => [
            'group' => 'analytics',
            'key' => 'yandex_webvisor',
            'config' => 'edugames.analytics.yandex.webvisor',
            'type' => 'bool',
        ],
        'analytics.yandex_clickmap' => [
            'group' => 'analytics',
            'key' => 'yandex_clickmap',
            'config' => 'edugames.analytics.yandex.clickmap',
            'type' => 'bool',
        ],
        'seo.index' => [
            'group' => 'seo',
            'key' => 'index',
            'config' => 'edugames.seo.index',
            'type' => 'bool',
        ],
        'seo.robots' => [
            'group' => 'seo',
            'key' => 'robots',
            'config' => 'edugames.seo.robots',
            'type' => 'string',
        ],
        'seo.theme_color' => [
            'group' => 'seo',
            'key' => 'theme_color',
            'config' => 'edugames.seo.theme_color',
            'type' => 'string',
        ],
        'contact.public_email' => [
            'group' => 'contact',
            'key' => 'public_email',
            'config' => 'edugames.contact.public_email',
            'type' => 'string',
        ],
        'contact.inbox_email' => [
            'group' => 'contact',
            'key' => 'inbox_email',
            'config' => 'edugames.contact.inbox',
            'type' => 'string',
        ],
        'contact.telegram_handle' => [
            'group' => 'contact',
            'key' => 'telegram_handle',
            'config' => 'edugames.contact.telegram_handle',
            'type' => 'string',
        ],
        'limits.image_max_kb' => [
            'group' => 'limits',
            'key' => 'image_max_kb',
            'config' => [
                'edugames.media.photo_max_kb',
                'games.cover.max_kb',
                'games.questions.image_max_kb',
                'support.attachments.max_size_kb',
            ],
            'type' => 'int',
        ],
        'limits.support_max_files' => [
            'group' => 'limits',
            'key' => 'support_max_files',
            'config' => 'support.attachments.max_files',
            'type' => 'int',
        ],
        'limits.material_share_link_days' => [
            'group' => 'limits',
            'key' => 'material_share_link_days',
            'config' => 'edugames.materials.share_links.default_days',
            'type' => 'int',
        ],
        'ai.generation_enabled' => [
            'group' => 'ai',
            'key' => 'generation_enabled',
            'config' => 'edugames.openai.generation_enabled',
            'type' => 'bool',
        ],
        'ai.openai_model' => [
            'group' => 'ai',
            'key' => 'openai_model',
            'config' => 'edugames.openai.model',
            'type' => 'string',
        ],
        'ai.admin_translation_enabled' => [
            'group' => 'ai',
            'key' => 'admin_translation_enabled',
            'config' => 'edugames.admin_translation.enabled',
            'type' => 'bool',
        ],
        'payments.default_plan_code' => [
            'group' => 'payments',
            'key' => 'default_plan_code',
            'config' => 'edugames.payments.defaults.plan_code',
            'type' => 'string',
        ],
        'payments.default_provider' => [
            'group' => 'payments',
            'key' => 'default_provider',
            'config' => 'edugames.payments.defaults.provider',
            'type' => 'string',
        ],
        'payments.rail_order_by_country_enabled' => [
            'group' => 'payments',
            'key' => 'rail_order_by_country_enabled',
            'config' => 'edugames.payments.rail_order_by_country_enabled',
            'type' => 'bool',
        ],
        'payments.country_priced_pricing_page_enabled' => [
            'group' => 'payments',
            'key' => 'country_priced_pricing_page_enabled',
            'config' => 'edugames.payments.defaults.country_priced_pricing_page_enabled',
            'type' => 'bool',
        ],
        'games.multiplayer_plus_only' => [
            'group' => 'games',
            'key' => 'multiplayer_plus_only',
            'config' => 'games.free_games_multiplayer.plus_only',
            'type' => 'bool',
        ],
        'telegram.enabled' => [
            'group' => 'telegram',
            'key' => 'enabled',
            'config' => 'edugames.notifications.telegram.enabled',
            'type' => 'bool',
        ],
        'telegram.bot_username' => [
            'group' => 'telegram',
            'key' => 'bot_username',
            'config' => 'edugames.notifications.telegram.bot_username',
            'type' => 'string',
        ],
        'telegram.bot_token' => [
            'group' => 'telegram',
            'key' => 'bot_token',
            'config' => 'edugames.notifications.telegram.bot_token',
            'type' => self::TYPE_SECRET,
        ],
        'telegram.webhook_secret' => [
            'group' => 'telegram',
            'key' => 'webhook_secret',
            'config' => 'edugames.notifications.telegram.webhook_secret',
            'type' => self::TYPE_SECRET,
        ],
    ];

    /**
     * One-off migration map: values that used to live in .env and are now managed
     * from Admin -> Settings. `settings:import-env` copies them into app_settings
     * so removing the key from .env does not blank the setting.
     *
     * @var array<string, string>
     */
    private const ENV_IMPORTS = [
        'social.telegram_url' => 'SOCIAL_TELEGRAM_URL',
        'social.instagram_url' => 'SOCIAL_INSTAGRAM_URL',
        'social.facebook_url' => 'SOCIAL_FACEBOOK_URL',
        'social.youtube_url' => 'SOCIAL_YOUTUBE_URL',
        'social.x_url' => 'SOCIAL_X_URL',
        'analytics.enabled' => 'ANALYTICS_ENABLED',
        'analytics.google_measurement_id' => 'GOOGLE_ANALYTICS_MEASUREMENT_ID',
        'analytics.yandex_metrika_id' => 'YANDEX_METRIKA_ID',
        'analytics.yandex_webvisor' => 'YANDEX_METRIKA_WEBVISOR',
        'analytics.yandex_clickmap' => 'YANDEX_METRIKA_CLICKMAP',
        'limits.image_max_kb' => 'UPLOAD_IMAGE_MAX_KB',
        'telegram.enabled' => 'TELEGRAM_NOTIFICATIONS_ENABLED',
        'telegram.bot_username' => 'TELEGRAM_BOT_USERNAME',
        'telegram.bot_token' => 'TELEGRAM_BOT_TOKEN',
        'telegram.webhook_secret' => 'TELEGRAM_WEBHOOK_SECRET',
    ];

    /**
     * Models the admin may pick for the material generators. Keys stay in sync
     * with the models the OpenAI integration is verified against.
     *
     * @var array<int, string>
     */
    public const OPENAI_MODELS = [
        'gpt-6-luna',
        'gpt-4o-mini',
        'gpt-4o',
        'gpt-4.1-mini',
        'gpt-4.1',
    ];

    /**
     * @var array<int, string>
     */
    private const WORKER_SETTINGS = [
        'social.telegram_url',
        'ai.openai_model',
        'telegram.enabled',
        'telegram.bot_username',
        'telegram.bot_token',
        'telegram.webhook_secret',
    ];

    private static ?bool $storageReady = null;

    /**
     * Container key holding the config values as they stood before the DB
     * overrides were layered on. Bound to the app rather than a class static so
     * it cannot leak between test cases or queued jobs.
     */
    private const FILE_DEFAULTS_KEY = 'admin.settings.file_defaults';

    public function __construct(
        private readonly AdminAuditLogService $audit,
    ) {}

    public function applyRuntimeOverrides(): void
    {
        $overrides = $this->runtimeOverrides();

        if ($overrides === []) {
            return;
        }

        // Snapshot what config held before the DB layer covered it. Re-reading the
        // config file later would be wrong under `config:cache`, where .env is
        // never loaded and every env() default would come back null.
        $defaults = $this->fileDefaults();

        foreach (array_keys($overrides) as $path) {
            if (! array_key_exists($path, $defaults)) {
                $defaults[$path] = config($path);
            }
        }

        app()->instance(self::FILE_DEFAULTS_KEY, $defaults);

        config($overrides);
    }

    /**
     * The value a fresh boot would resolve now: the stored override when one exists,
     * otherwise the file default captured before this process applied its overrides.
     * A long-lived worker reads it to see an operator's change without a restart.
     */
    public function currentValue(string $name): mixed
    {
        $path = self::configPaths($name)[0];
        $overrides = $this->runtimeOverrides();

        if (array_key_exists($path, $overrides)) {
            return $overrides[$path];
        }

        $defaults = $this->fileDefaults();

        return array_key_exists($path, $defaults) ? $defaults[$path] : config($path);
    }

    /**
     * @return array<string, mixed>
     */
    private function fileDefaults(): array
    {
        return app()->bound(self::FILE_DEFAULTS_KEY) ? (array) app(self::FILE_DEFAULTS_KEY) : [];
    }

    /**
     * Stored settings whose value merely restates the config-file default, so the
     * row can be dropped without changing what the application resolves today.
     *
     * @return array<string, mixed>
     */
    public function redundantSettings(): array
    {
        $redundant = [];
        $defaults = $this->fileDefaults();

        foreach (AppSetting::query()->get() as $setting) {
            $name = $setting->group.'.'.$setting->key;

            // Credentials are never pruned: dropping the row would fall back to the
            // .env value the encrypted store exists to replace, and reporting one
            // would print it to the console.
            if (! array_key_exists($name, self::DEFINITIONS) || self::isSecret($name)) {
                continue;
            }

            $path = self::configPaths($name)[0];

            if (! array_key_exists($path, $defaults)) {
                continue;
            }

            $stored = $this->decodeFromStorage($name, $setting->value);
            $default = $defaults[$path];

            if ($stored === $default) {
                $redundant[$name] = $stored;
            }
        }

        return $redundant;
    }

    /**
     * @param  array<int, string>  $names
     */
    public function forget(array $names): int
    {
        $deleted = 0;

        foreach ($names as $name) {
            if (! array_key_exists($name, self::DEFINITIONS)) {
                continue;
            }

            $deleted += AppSetting::query()
                ->where('group', self::DEFINITIONS[$name]['group'])
                ->where('key', self::DEFINITIONS[$name]['key'])
                ->delete();
        }

        if ($deleted > 0) {
            Cache::forget(self::CACHE_KEY);
        }

        return $deleted;
    }

    /**
     * Copies the legacy .env values into app_settings so the keys can be dropped
     * from .env without blanking the setting. Existing rows are never overwritten.
     *
     * @param  array<string, string|null>|null  $values  defaults to the environment file
     * @return array<int, string> the setting names that were imported
     */
    public function importEnvDefaults(?array $values = null): array
    {
        $values ??= $this->environmentFileValues();
        $imported = [];

        foreach (self::ENV_IMPORTS as $name => $envKey) {
            $definition = self::DEFINITIONS[$name];

            $exists = AppSetting::query()
                ->where('group', $definition['group'])
                ->where('key', $definition['key'])
                ->exists();

            if ($exists) {
                continue;
            }

            $raw = trim((string) ($values[$envKey] ?? ''));

            if ($raw === '') {
                continue;
            }

            $value = match ($definition['type']) {
                'bool' => filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false,
                'int' => (int) $raw,
                default => (string) $raw,
            };

            AppSetting::query()->create([
                'group' => $definition['group'],
                'key' => $definition['key'],
                'type' => $definition['type'],
                'value' => $this->encodeForStorage($name, $value),
                'updated_by_id' => null,
            ]);

            $imported[] = $name;
        }

        if ($imported !== []) {
            Cache::forget(self::CACHE_KEY);
            $this->applyRuntimeOverrides();
        }

        return $imported;
    }

    /**
     * Reads the environment file directly instead of env(): once the config is
     * cached in production, Laravel never loads .env and env() returns null.
     *
     * @return array<string, string|null>
     */
    private function environmentFileValues(): array
    {
        $path = app()->environmentFilePath();

        if (! is_file($path)) {
            return [];
        }

        try {
            return Dotenv::createArrayBacked(dirname($path), basename($path))->safeLoad();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, string>
     */
    public function paymentProviderOptions(): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $provider): string => trim((string) $provider),
            (array) config('edugames.payments.providers_order', []),
        )));
    }

    /**
     * @return array<string, mixed>
     */
    public function formData(): array
    {
        return [
            'social' => [
                'telegram_url' => $this->stringValue('social.telegram_url'),
                'instagram_url' => $this->stringValue('social.instagram_url'),
                'facebook_url' => $this->stringValue('social.facebook_url'),
                'youtube_url' => $this->stringValue('social.youtube_url'),
                'x_url' => $this->stringValue('social.x_url'),
            ],
            'security' => [
                'frontend_enabled' => $this->contentProtectionEnabled(),
                'registration_enabled' => (bool) $this->resolvedValue('security.registration_enabled'),
                'organizations_enabled' => (bool) $this->resolvedValue('security.organizations_enabled'),
            ],
            'devices' => [
                'session_lifetime' => (int) $this->resolvedValue('devices.session_lifetime'),
                'expire_on_close' => (bool) $this->resolvedValue('devices.expire_on_close'),
            ],
            'referral' => [
                'credits_worksheet' => (int) $this->resolvedValue('referral.credits_worksheet'),
                'credits_math_crossword' => (int) $this->resolvedValue('referral.credits_math_crossword'),
                'credits_crossword' => (int) $this->resolvedValue('referral.credits_crossword'),
                'credits_topic' => (int) $this->resolvedValue('referral.credits_topic'),
                'plus_interval' => (int) $this->resolvedValue('referral.plus_interval'),
                'plus_days' => (int) $this->resolvedValue('referral.plus_days'),
                'invitee_credits' => (int) $this->resolvedValue('referral.invitee_credits'),
                'max_qualified_per_day' => (int) $this->resolvedValue('referral.max_qualified_per_day'),
                'max_qualified_total' => (int) $this->resolvedValue('referral.max_qualified_total'),
            ],
            'analytics' => [
                'enabled' => (bool) $this->resolvedValue('analytics.enabled'),
                'google_measurement_id' => $this->stringValue('analytics.google_measurement_id'),
                'yandex_metrika_id' => $this->stringValue('analytics.yandex_metrika_id'),
                'yandex_webvisor' => (bool) $this->resolvedValue('analytics.yandex_webvisor'),
                'yandex_clickmap' => (bool) $this->resolvedValue('analytics.yandex_clickmap'),
            ],
            'seo' => [
                'index' => (bool) $this->resolvedValue('seo.index'),
                'robots' => $this->stringValue('seo.robots'),
                'theme_color' => $this->stringValue('seo.theme_color'),
            ],
            'contact' => [
                'public_email' => $this->stringValue('contact.public_email'),
                'inbox_email' => $this->stringValue('contact.inbox_email'),
                'telegram_handle' => $this->stringValue('contact.telegram_handle'),
            ],
            'limits' => [
                'image_max_kb' => (int) $this->resolvedValue('limits.image_max_kb'),
                'support_max_files' => (int) $this->resolvedValue('limits.support_max_files'),
                'material_share_link_days' => (int) $this->resolvedValue('limits.material_share_link_days'),
            ],
            'ai' => [
                'generation_enabled' => (bool) $this->resolvedValue('ai.generation_enabled'),
                'openai_model' => $this->stringValue('ai.openai_model'),
                'admin_translation_enabled' => (bool) $this->resolvedValue('ai.admin_translation_enabled'),
            ],
            'payments' => [
                'default_plan_code' => $this->stringValue('payments.default_plan_code'),
                'default_provider' => $this->stringValue('payments.default_provider'),
                'rail_order_by_country_enabled' => (bool) $this->resolvedValue('payments.rail_order_by_country_enabled'),
                'country_priced_pricing_page_enabled' => (bool) $this->resolvedValue('payments.country_priced_pricing_page_enabled'),
            ],
            'games' => [
                'multiplayer_plus_only' => (bool) $this->resolvedValue('games.multiplayer_plus_only'),
            ],
            'telegram' => [
                'enabled' => (bool) $this->resolvedValue('telegram.enabled'),
                'bot_username' => $this->stringValue('telegram.bot_username'),
                // Secrets are never echoed back into the Livewire payload; the form
                // only reports whether one is configured.
                'bot_token' => '',
                'webhook_secret' => '',
                'bot_token_set' => filled($this->stringValue('telegram.bot_token')),
                'webhook_secret_set' => filled($this->stringValue('telegram.webhook_secret')),
            ],
        ];
    }

    public function save(array $data, User $actor): int
    {
        $normalized = $this->normalizePayload(array_replace_recursive($this->formData(), $data));
        $current = $this->resolvedFlatValues();

        // The form hides these fields from a non-superadmin, but `visible()` is a UI
        // guard only: a crafted payload must not open registration, launch the
        // commercial team plans, switch the paid AI model, or move the rail and the
        // currency the pricing page quotes.
        if (! $actor->isSuperAdmin()) {
            $normalized['security.registration_enabled'] = (bool) ($current['security.registration_enabled'] ?? true);
            $normalized['security.organizations_enabled'] = (bool) ($current['security.organizations_enabled'] ?? false);
            $normalized['ai.generation_enabled'] = (bool) ($current['ai.generation_enabled'] ?? true);
            $normalized['ai.openai_model'] = (string) ($current['ai.openai_model'] ?? 'gpt-4o-mini');
            $normalized['payments.rail_order_by_country_enabled'] = (bool) ($current['payments.rail_order_by_country_enabled'] ?? true);
            $normalized['payments.country_priced_pricing_page_enabled'] = (bool) ($current['payments.country_priced_pricing_page_enabled'] ?? false);
        }

        [$before, $after] = $this->changes($current, $normalized);

        if ($after === []) {
            return 0;
        }

        // Only the settings that actually moved are persisted. Writing the whole
        // definition set on every save filled app_settings with rows that merely
        // restate the config-file default and obscured what an admin really changed.
        DB::transaction(function () use ($actor, $after, $before): void {
            foreach ($after as $name => $value) {
                $definition = self::DEFINITIONS[$name];

                AppSetting::query()->updateOrCreate(
                    [
                        'group' => $definition['group'],
                        'key' => $definition['key'],
                    ],
                    [
                        'type' => $definition['type'],
                        'value' => $this->encodeForStorage($name, $value),
                        'updated_by_id' => $actor->getKey(),
                    ],
                );
            }

            $this->audit->record(
                $actor,
                null,
                'settings.updated',
                __('admin.audit.summaries.settings_updated'),
                before: $this->redactSecrets($before),
                after: $this->redactSecrets($after),
                context: [
                    'groups' => collect(array_keys($after))
                        ->map(fn (string $name): string => (string) str($name)->before('.'))
                        ->unique()
                        ->values()
                        ->all(),
                ],
            );
        });

        Cache::forget(self::CACHE_KEY);
        $this->applyRuntimeOverrides();

        foreach (self::WORKER_SETTINGS as $name) {
            if ((string) ($before[$name] ?? '') !== (string) ($after[$name] ?? '')) {
                $this->restartWorkers();

                break;
            }
        }

        return count($after);
    }

    private function restartWorkers(): void
    {
        try {
            Artisan::call('queue:restart');
        } catch (\Throwable $exception) {
            Log::error('admin.settings.worker_restart_failed', ['exception' => $exception::class]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runtimeOverrides(): array
    {
        if (! $this->storageIsReady()) {
            return [];
        }

        // The cache holds ciphertext only. Caching the decrypted map would write
        // live credentials into the cache store in plaintext, defeating the
        // encryption at rest that encodeForStorage() provides.
        $cached = Cache::remember(self::CACHE_KEY, 300, function (): array {
            $stored = [];

            foreach (AppSetting::query()->get() as $setting) {
                $name = $setting->group.'.'.$setting->key;

                if (array_key_exists($name, self::DEFINITIONS)) {
                    $stored[$name] = $setting->value;
                }
            }

            return $stored;
        });

        $overrides = [];

        foreach ($cached as $name => $raw) {
            // A map cached before a definition was retired can still name it.
            if (! array_key_exists($name, self::DEFINITIONS)) {
                continue;
            }

            $value = $this->decodeSettingValue($name, $raw);

            // An undecryptable secret (rotated APP_KEY) must fall through to the
            // config/env value instead of overriding it with null.
            if ($value === null && self::isSecret($name)) {
                continue;
            }

            foreach (self::configPaths($name) as $path) {
                $overrides[$path] = $value;
            }
        }

        if (array_key_exists('security.frontend_enabled', $cached)
            || array_key_exists('security.tug_of_war_security_enabled', $cached)
            || array_key_exists('security.free_games_security_enabled', $cached)) {
            $enabled = $this->storedBool($cached, 'security.frontend_enabled')
                || $this->storedBool($cached, 'security.tug_of_war_security_enabled')
                || $this->storedBool($cached, 'security.free_games_security_enabled');

            $overrides['edugames.security.frontend_enabled'] = $enabled;
            $overrides['edugames.games.tug_of_war.security_enabled'] = $enabled;
            $overrides['edugames.games.free.security_enabled'] = $enabled;
        }

        return $overrides;
    }

    /**
     * @return array<int, string>
     */
    private static function configPaths(string $name): array
    {
        return (array) self::DEFINITIONS[$name]['config'];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePayload(array $data): array
    {
        return [
            'social.telegram_url' => $this->normalizeUrl(data_get($data, 'social.telegram_url'), 'social.telegram_url', 'admin.settings.social.telegram_url'),
            'social.instagram_url' => $this->normalizeUrl(data_get($data, 'social.instagram_url'), 'social.instagram_url', 'admin.settings.social.instagram_url'),
            'social.facebook_url' => $this->normalizeUrl(data_get($data, 'social.facebook_url'), 'social.facebook_url', 'admin.settings.social.facebook_url'),
            'social.youtube_url' => $this->normalizeUrl(data_get($data, 'social.youtube_url'), 'social.youtube_url', 'admin.settings.social.youtube_url'),
            'social.x_url' => $this->normalizeUrl(data_get($data, 'social.x_url'), 'social.x_url', 'admin.settings.social.x_url'),
            'security.frontend_enabled' => (bool) data_get($data, 'security.frontend_enabled', false),
            'security.registration_enabled' => (bool) data_get($data, 'security.registration_enabled', true),
            'security.organizations_enabled' => (bool) data_get($data, 'security.organizations_enabled', false),
            'devices.session_lifetime' => $this->normalizeInteger(
                data_get($data, 'devices.session_lifetime'),
                'devices.session_lifetime',
                'admin.settings.devices.session_lifetime',
                15,
                10080,
            ),
            'devices.expire_on_close' => (bool) data_get($data, 'devices.expire_on_close', false),
            'referral.credits_worksheet' => $this->normalizeInteger(
                data_get($data, 'referral.credits_worksheet'),
                'referral.credits_worksheet',
                'admin.settings.referral.credits_worksheet',
                0,
                100,
            ),
            'referral.credits_math_crossword' => $this->normalizeInteger(
                data_get($data, 'referral.credits_math_crossword'),
                'referral.credits_math_crossword',
                'admin.settings.referral.credits_math_crossword',
                0,
                100,
            ),
            'referral.credits_crossword' => $this->normalizeInteger(
                data_get($data, 'referral.credits_crossword'),
                'referral.credits_crossword',
                'admin.settings.referral.credits_crossword',
                0,
                100,
            ),
            'referral.credits_topic' => $this->normalizeInteger(
                data_get($data, 'referral.credits_topic'),
                'referral.credits_topic',
                'admin.settings.referral.credits_topic',
                0,
                100,
            ),
            'referral.plus_interval' => $this->normalizeInteger(
                data_get($data, 'referral.plus_interval'),
                'referral.plus_interval',
                'admin.settings.referral.plus_interval',
                1,
                100,
            ),
            'referral.plus_days' => $this->normalizeInteger(
                data_get($data, 'referral.plus_days'),
                'referral.plus_days',
                'admin.settings.referral.plus_days',
                0,
                365,
            ),
            'referral.invitee_credits' => $this->normalizeInteger(
                data_get($data, 'referral.invitee_credits'),
                'referral.invitee_credits',
                'admin.settings.referral.invitee_credits',
                0,
                100,
            ),
            'referral.max_qualified_per_day' => $this->normalizeInteger(
                data_get($data, 'referral.max_qualified_per_day'),
                'referral.max_qualified_per_day',
                'admin.settings.referral.max_qualified_per_day',
                0,
                1000,
            ),
            'referral.max_qualified_total' => $this->normalizeInteger(
                data_get($data, 'referral.max_qualified_total'),
                'referral.max_qualified_total',
                'admin.settings.referral.max_qualified_total',
                0,
                10000,
            ),
            'analytics.enabled' => (bool) data_get($data, 'analytics.enabled', false),
            'analytics.google_measurement_id' => $this->normalizePattern(
                data_get($data, 'analytics.google_measurement_id'),
                '/^(G|UA|AW|GT|GTM)-[A-Z0-9\-]{4,20}$/i',
                'analytics.google_measurement_id',
                'admin.settings.analytics.google_measurement_id',
            ),
            'analytics.yandex_metrika_id' => $this->normalizePattern(
                data_get($data, 'analytics.yandex_metrika_id'),
                '/^[0-9]{5,12}$/',
                'analytics.yandex_metrika_id',
                'admin.settings.analytics.yandex_metrika_id',
            ),
            'analytics.yandex_webvisor' => (bool) data_get($data, 'analytics.yandex_webvisor', false),
            'analytics.yandex_clickmap' => (bool) data_get($data, 'analytics.yandex_clickmap', false),
            'seo.index' => (bool) data_get($data, 'seo.index', false),
            'seo.robots' => $this->normalizeString(data_get($data, 'seo.robots'), 255) ?? 'index, follow',
            'seo.theme_color' => $this->normalizePattern(
                data_get($data, 'seo.theme_color'),
                '/^#[0-9a-f]{6}$/i',
                'seo.theme_color',
                'admin.settings.seo.theme_color',
            ) ?? '#20b8e7',
            'contact.public_email' => $this->normalizeEmail(data_get($data, 'contact.public_email'), 'contact.public_email', 'admin.settings.contact.public_email'),
            'contact.inbox_email' => $this->normalizeEmail(data_get($data, 'contact.inbox_email'), 'contact.inbox_email', 'admin.settings.contact.inbox_email'),
            'contact.telegram_handle' => $this->normalizePattern(
                data_get($data, 'contact.telegram_handle'),
                '/^@[A-Za-z0-9_]{4,32}$/',
                'contact.telegram_handle',
                'admin.settings.contact.telegram_handle',
            ),
            'limits.image_max_kb' => $this->normalizeInteger(
                data_get($data, 'limits.image_max_kb'),
                'limits.image_max_kb',
                'admin.settings.limits.image_max_kb',
                256,
                UploadPolicy::MAX_IMAGE_MAX_KB,
            ),
            'limits.support_max_files' => $this->normalizeInteger(
                data_get($data, 'limits.support_max_files'),
                'limits.support_max_files',
                'admin.settings.limits.support_max_files',
                1,
                20,
            ),
            'limits.material_share_link_days' => $this->normalizeInteger(
                data_get($data, 'limits.material_share_link_days'),
                'limits.material_share_link_days',
                'admin.settings.limits.material_share_link_days',
                1,
                365,
            ),
            'ai.generation_enabled' => (bool) data_get($data, 'ai.generation_enabled', false),
            'ai.openai_model' => $this->normalizeOption(
                data_get($data, 'ai.openai_model'),
                self::OPENAI_MODELS,
                'ai.openai_model',
                'admin.settings.ai.openai_model',
            ) ?? 'gpt-4o-mini',
            'ai.admin_translation_enabled' => (bool) data_get($data, 'ai.admin_translation_enabled', false),
            'games.multiplayer_plus_only' => (bool) data_get($data, 'games.multiplayer_plus_only', false),
            'payments.default_plan_code' => $this->normalizeString(data_get($data, 'payments.default_plan_code'), 64) ?? 'vip',
            'payments.default_provider' => $this->normalizeOption(
                data_get($data, 'payments.default_provider'),
                $this->paymentProviderOptions(),
                'payments.default_provider',
                'admin.settings.payments.default_provider',
            ) ?? 'paynet',
            // Absent input keeps the rail order country-aware: this switch ships on, so a
            // payload that omits it may not be read as a request to turn it off.
            'payments.rail_order_by_country_enabled' => (bool) data_get($data, 'payments.rail_order_by_country_enabled', true),
            'payments.country_priced_pricing_page_enabled' => (bool) data_get($data, 'payments.country_priced_pricing_page_enabled', false),
            'telegram.enabled' => $this->normalizeTelegramEnabled($data),
            'telegram.bot_username' => $this->normalizePattern(
                data_get($data, 'telegram.bot_username'),
                '/^@?[A-Za-z0-9_]{5,32}$/',
                'telegram.bot_username',
                'admin.settings.telegram.bot_username',
            ),
            'telegram.bot_token' => $this->normalizeSecret(
                data_get($data, 'telegram.bot_token'),
                'telegram.bot_token',
                '/^\d{6,12}:[A-Za-z0-9_-]{30,}$/',
                'telegram.bot_token',
                'admin.settings.telegram.bot_token',
            ),
            // Telegram signs every webhook with this value; 32 chars is the floor
            // enforceProductionSecurityConfig() also asserts.
            'telegram.webhook_secret' => $this->normalizeSecret(
                data_get($data, 'telegram.webhook_secret'),
                'telegram.webhook_secret',
                '/^[A-Za-z0-9_-]{32,256}$/',
                'telegram.webhook_secret',
                'admin.settings.telegram.webhook_secret',
            ),
        ];
    }

    /**
     * Enabling Telegram without a complete credential set would leave the channel
     * on with nothing to send through, so the toggle is refused at the form rather
     * than silently disabled later at boot.
     *
     * @param  array<string, mixed>  $data
     */
    private function normalizeTelegramEnabled(array $data): bool
    {
        if (! (bool) data_get($data, 'telegram.enabled', false)) {
            return false;
        }

        $token = trim((string) ($this->normalizeString(data_get($data, 'telegram.bot_token'), 255) ?? $this->stringValue('telegram.bot_token')));
        $secret = trim((string) ($this->normalizeString(data_get($data, 'telegram.webhook_secret'), 256) ?? $this->stringValue('telegram.webhook_secret')));
        $username = trim((string) ($this->normalizeString(data_get($data, 'telegram.bot_username'), 33) ?? $this->stringValue('telegram.bot_username')));

        if ($token === '' || $username === '' || strlen($secret) < 32) {
            throw ValidationException::withMessages([
                'data.telegram.enabled' => __('admin.settings.telegram.incomplete'),
            ]);
        }

        return true;
    }

    private function normalizeString(mixed $value, int $maxLength): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    private function normalizeUrl(mixed $value, string $field, string $attribute): ?string
    {
        $normalized = $this->normalizeString($value, 255);

        if ($normalized === null) {
            return null;
        }

        if (filter_var($normalized, FILTER_VALIDATE_URL) === false) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.url', ['attribute' => __($attribute)]),
            ]);
        }

        return $normalized;
    }

    private function normalizeEmail(mixed $value, string $field, string $attribute): ?string
    {
        $normalized = $this->normalizeString($value, 190);

        if ($normalized === null) {
            return null;
        }

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.email', ['attribute' => __($attribute)]),
            ]);
        }

        return $normalized;
    }

    private function normalizePattern(mixed $value, string $pattern, string $field, string $attribute): ?string
    {
        $normalized = $this->normalizeString($value, 255);

        if ($normalized === null) {
            return null;
        }

        if (preg_match($pattern, $normalized) !== 1) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.regex', ['attribute' => __($attribute)]),
            ]);
        }

        return $normalized;
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function normalizeOption(mixed $value, array $allowed, string $field, string $attribute): ?string
    {
        $normalized = $this->normalizeString($value, 64);

        if ($normalized === null) {
            return null;
        }

        if (! in_array($normalized, $allowed, true)) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.in', ['attribute' => __($attribute)]),
            ]);
        }

        return $normalized;
    }

    private function normalizeInteger(mixed $value, string $field, string $attribute, int $min, int $max): int
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.numeric', ['attribute' => __($attribute)]),
            ]);
        }

        $normalized = (int) round((float) $value);

        if ($normalized < $min || $normalized > $max) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.between.numeric', [
                    'attribute' => __($attribute),
                    'min' => $min,
                    'max' => $max,
                ]),
            ]);
        }

        return $normalized;
    }

    private function stringValue(string $name): ?string
    {
        $value = $this->resolvedValue($name);

        return filled($value) ? trim((string) $value) : null;
    }

    private static function isSecret(string $name): bool
    {
        return (self::DEFINITIONS[$name]['type'] ?? null) === self::TYPE_SECRET;
    }

    /**
     * Secrets are encrypted before they reach the `app_settings` row, so a database
     * dump or a stray query log never exposes a live bot credential.
     */
    private function encodeForStorage(string $name, mixed $value): mixed
    {
        if (! self::isSecret($name) || ! is_string($value) || $value === '') {
            return $value;
        }

        return Crypt::encryptString($value);
    }

    private function decodeFromStorage(string $name, mixed $value): mixed
    {
        if (! self::isSecret($name) || ! is_string($value) || $value === '') {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            // A row written before this setting became a secret, or one encrypted
            // under a rotated APP_KEY: treat it as unset rather than breaking boot.
            Log::warning('admin.settings.secret_unreadable', ['setting' => $name]);

            return null;
        }
    }

    private function decodeSettingValue(string $name, mixed $value): mixed
    {
        $value = $this->decodeFromStorage($name, $value);

        return match (self::DEFINITIONS[$name]['type'] ?? null) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false,
            'int' => is_numeric($value) ? (int) $value : $value,
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private function storedBool(array $stored, string $name): bool
    {
        return array_key_exists($name, $stored)
            && (bool) $this->decodeSettingValue($name, $stored[$name]);
    }

    private function contentProtectionEnabled(): bool
    {
        return (bool) $this->resolvedValue('security.frontend_enabled')
            || (bool) $this->resolvedValue('security.tug_of_war_security_enabled')
            || (bool) $this->resolvedValue('security.free_games_security_enabled');
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function redactSecrets(array $values): array
    {
        foreach ($values as $name => $value) {
            if (self::isSecret((string) $name) && filled($value)) {
                $values[$name] = self::SECRET_PLACEHOLDER;
            }
        }

        return $values;
    }

    /**
     * Blank input keeps the stored credential: the form never receives the real
     * value, so an empty field means "unchanged", not "clear this".
     */
    private function normalizeSecret(mixed $value, string $name, string $pattern, string $field, string $attribute): ?string
    {
        $submitted = trim((string) $value);

        if ($submitted === '' || $submitted === self::SECRET_PLACEHOLDER) {
            return $this->stringValue($name);
        }

        if (preg_match($pattern, $submitted) !== 1) {
            throw ValidationException::withMessages([
                'data.'.$field => __('validation.regex', ['attribute' => __($attribute)]),
            ]);
        }

        return $submitted;
    }

    private function resolvedValue(string $name): mixed
    {
        return config(self::configPaths($name)[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedFlatValues(): array
    {
        return collect(self::DEFINITIONS)
            ->mapWithKeys(fn (array $definition, string $name): array => [
                $name => $this->resolvedValue($name),
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $next
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function changes(array $current, array $next): array
    {
        $before = [];
        $after = [];

        foreach ($next as $name => $value) {
            $existing = $current[$name] ?? null;

            if ($existing === $value) {
                continue;
            }

            if (is_float($existing) || is_float($value)) {
                if ((float) $existing === (float) $value) {
                    continue;
                }
            }

            $before[$name] = $existing;
            $after[$name] = $value;
        }

        return [$before, $after];
    }

    /**
     * Memoised per process so a booted request costs no extra schema query. Tests
     * re-check every time because the schema state changes between test cases.
     */
    private function storageIsReady(): bool
    {
        if (self::$storageReady !== null && ! app()->runningUnitTests()) {
            return self::$storageReady;
        }

        try {
            self::$storageReady = Schema::hasTable((new AppSetting)->getTable());
        } catch (\Throwable) {
            self::$storageReady = false;
        }

        return self::$storageReady;
    }
}

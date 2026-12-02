<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\EmailDomainStatus;
use App\Models\EmailDomainVerdict;
use App\Models\User;
use App\Support\EmailTypoSuggester;
use App\Support\PlaceholderEmail;
use App\Support\UserProfileData;
use Closure;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

class UserInfolist
{
    public static function emailDomainStateLabel(User $record): ?string
    {
        $email = (string) $record->email;

        if ($email === '' || PlaceholderEmail::isUndeliverable($email)) {
            return null;
        }

        $domain = EmailDomainVerdict::domainOf($email);

        if (EmailTypoSuggester::isKnownTypo($domain)) {
            return __('admin.users.email_domain_typo');
        }

        $verdict = EmailDomainVerdict::query()->where('domain', $domain)->value('verdict');

        return EmailDomainStatus::normalize($verdict) === EmailDomainStatus::Dead
            ? __('admin.users.email_domain_dead')
            : null;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('admin.users.overview_section'))
                    ->icon('heroicon-o-user-circle')
                    ->extraAttributes(['class' => 'admin-user-hero'])
                    ->columns([
                        'sm' => 2,
                        'xl' => 6,
                    ])
                    ->schema([
                        ImageEntry::make('avatar_url')
                            ->label(__('admin.users.avatar'))
                            ->state(fn (User $record): string => UserProfileData::adminAvatarUrl($record))
                            ->circular()
                            ->imageSize(88)
                            ->defaultImageUrl(UserProfileData::defaultAvatarUrl())
                            ->checkFileExistence(false)
                            ->extraImgAttributes([
                                'loading' => 'eager',
                                'decoding' => 'async',
                            ]),
                        TextEntry::make('name')
                            ->label(__('admin.fields.name'))
                            ->icon('heroicon-o-user-circle')
                            ->size('xl')
                            ->weight('semibold'),
                        TextEntry::make('username')
                            ->label(__('admin.fields.username'))
                            ->icon('heroicon-o-at-symbol')
                            ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '@'.$state : null)
                            ->placeholder('-'),
                        TextEntry::make('email')
                            ->label(__('admin.fields.email'))
                            ->icon('heroicon-o-envelope')
                            ->copyable(),
                        TextEntry::make('email_domain_state')
                            ->label(__('admin.fields.email_domain_state'))
                            ->state(fn (User $record): ?string => self::emailDomainStateLabel($record))
                            ->badge()
                            ->color('warning')
                            ->visible(fn (User $record): bool => self::emailDomainStateLabel($record) !== null),
                        TextEntry::make('roles.name')
                            ->label(__('admin.users.role_column'))
                            ->icon('heroicon-o-shield-check')
                            ->state(fn (User $record): string => UserProfileData::roleLabel($record))
                            ->badge()
                            ->placeholder('-'),
                        TextEntry::make('profile.country.name')
                            ->label(__('admin.fields.country'))
                            ->icon('heroicon-o-flag')
                            ->placeholder('-'),
                        TextEntry::make('registered_via')
                            ->label(__('admin.fields.registered_via'))
                            ->icon(fn (?string $state): string => $state === 'google' ? 'heroicon-o-globe-alt' : 'heroicon-o-envelope')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => __('admin.users.registration_methods.'.($state ?: 'email'))),
                        TextEntry::make('active_subscription_plan')
                            ->label(__('admin.users.active_subscription'))
                            ->icon('heroicon-o-sparkles')
                            ->state(fn (User $record): mixed => data_get($record, 'admin_overview.active_subscription_plan'))
                            ->visible(fn (): bool => self::canViewPayments())
                            ->wrap()
                            ->placeholder('-'),
                        TextEntry::make('active_subscription_until')
                            ->label(__('admin.users.active_subscription_until'))
                            ->icon('heroicon-o-clock')
                            ->state(fn (User $record): mixed => data_get($record, 'admin_overview.active_subscription_until'))
                            ->visible(fn (): bool => self::canViewPayments())
                            ->dateTime('d.m.Y H:i')
                            ->placeholder('-'),
                        TextEntry::make('locale')
                            ->label(__('admin.fields.locale'))
                            ->icon('heroicon-o-language')
                            ->badge()
                            ->placeholder('-'),
                        IconEntry::make('has_admin_access')
                            ->label(__('admin.fields.admin_access'))
                            ->state(fn (User $record): bool => $record->hasAdminAccess())
                            ->boolean(),
                        IconEntry::make('is_verified')
                            ->label(__('admin.fields.is_verified'))
                            ->boolean(),
                        IconEntry::make('is_ban')
                            ->label(__('admin.fields.is_ban'))
                            ->boolean(),
                        TextEntry::make('last_login_at')
                            ->label(__('admin.fields.last_login_at'))
                            ->icon('heroicon-o-clock')
                            ->dateTime('d.m.Y H:i')
                            ->placeholder('-'),
                        TextEntry::make('created_at')
                            ->label(__('admin.fields.created_at'))
                            ->icon('heroicon-o-calendar-days')
                            ->dateTime('d.m.Y H:i')
                            ->placeholder('-'),
                    ]),
                Grid::make([
                    'md' => 2,
                    'xl' => 4,
                ])
                    ->extraAttributes(['class' => 'admin-user-kpis'])
                    ->schema([
                        self::statCard(
                            __('admin.users.active_subscription'),
                            'active_subscription_plan_stat',
                            fn (User $record): mixed => data_get($record, 'admin_overview.active_subscription_plan'),
                            fn (): bool => self::canViewPayments(),
                            'heroicon-o-sparkles',
                        ),
                        self::statCard(
                            __('admin.payments.total_paid'),
                            'confirmed_payments_total',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.confirmed_payments_total'), 'UZS'),
                            fn (): bool => self::canViewPayments(),
                            'heroicon-o-banknotes',
                        ),
                        self::statCard(
                            __('admin.users.payments_count'),
                            'payments_count',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.payments_count')),
                            fn (): bool => self::canViewPayments(),
                            'heroicon-o-credit-card',
                        ),
                        self::statCard(
                            __('admin.withdrawals.total_withdrawn'),
                            'withdrawn_total',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.withdrawn_total'), 'UZS'),
                            fn (): bool => self::canViewWithdrawals(),
                            'heroicon-o-arrow-trending-down',
                        ),
                        self::statCard(
                            __('admin.users.content_plays_total'),
                            'content_plays_total',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.content_plays_total')),
                            fn (): bool => self::canViewContent(),
                            'heroicon-o-play-circle',
                        ),
                        self::statCard(
                            __('admin.users.quiz_questions_total'),
                            'quiz_questions_total',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.quiz_questions_total')),
                            fn (): bool => self::canViewContent(),
                            'heroicon-o-academic-cap',
                        ),
                        self::statCard(
                            __('admin.users.recent_devices'),
                            'devices_count',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.devices_count')),
                            fn (): bool => self::canViewAudit(),
                            'heroicon-o-computer-desktop',
                        ),
                        self::statCard(
                            __('admin.users.login_events_count'),
                            'login_events_count',
                            fn (User $record): string => self::formatNumber(data_get($record, 'admin_overview.login_events_count')),
                            fn (): bool => self::canViewAudit(),
                            'heroicon-o-arrow-right-circle',
                        ),
                    ]),
                Tabs::make(__('admin.users.details_tab'))
                    ->contained(false)
                    ->persistTabInQueryString('user-tab')
                    ->tabs([
                        Tab::make(__('admin.users.tabs.overview'))
                            ->icon('heroicon-o-user-circle')
                            ->schema(self::overviewTabSchema()),
                        Tab::make(__('admin.users.tabs.billing'))
                            ->icon('heroicon-o-banknotes')
                            ->visible(fn (): bool => self::canViewBilling())
                            ->schema(self::billingTabSchema()),
                        Tab::make(__('admin.users.tabs.content'))
                            ->icon('heroicon-o-play-circle')
                            ->visible(fn (): bool => self::canViewContent())
                            ->schema(self::contentTabSchema()),
                        Tab::make(__('admin.users.tabs.security'))
                            ->icon('heroicon-o-shield-check')
                            ->visible(fn (): bool => self::canViewAudit())
                            ->schema(self::securityTabSchema()),
                        Tab::make(__('admin.users.tabs.devices'))
                            ->icon('heroicon-o-computer-desktop')
                            ->visible(fn (): bool => self::canViewAudit())
                            ->schema(self::devicesTabSchema()),
                        Tab::make(__('admin.users.tabs.activity'))
                            ->icon('heroicon-o-chart-bar')
                            ->visible(fn (): bool => self::canViewAudit() || self::canViewSupport())
                            ->schema(self::activityTabSchema()),
                        Tab::make(__('admin.users.tabs.audit'))
                            ->icon('heroicon-o-clipboard-document-list')
                            ->visible(fn (): bool => self::canViewAudit())
                            ->schema(self::auditTabSchema()),
                    ]),
            ]);
    }

    private static function overviewTabSchema(): array
    {
        return [
            Section::make(__('admin.users.identity_section'))
                ->icon('heroicon-o-identification')
                ->columns([
                    'sm' => 2,
                    'xl' => 4,
                ])
                ->schema([
                    TextEntry::make('profile.display_name')
                        ->label(__('admin.fields.display_name'))
                        ->icon('heroicon-o-identification')
                        ->placeholder('-'),
                    TextEntry::make('email_verified_at')
                        ->label(__('admin.fields.email_verified_at'))
                        ->icon('heroicon-o-envelope')
                        ->dateTime('d.m.Y H:i')
                        ->placeholder('-'),
                    TextEntry::make('password_changed_at')
                        ->label(__('admin.fields.password_changed_at'))
                        ->icon('heroicon-o-key')
                        ->dateTime('d.m.Y H:i')
                        ->placeholder('-'),
                    TextEntry::make('profile.bio')
                        ->label(__('admin.fields.bio'))
                        ->icon('heroicon-o-document-text')
                        ->placeholder('-')
                        ->prose()
                        ->columnSpanFull(),
                ]),
        ];
    }

    private static function billingTabSchema(): array
    {
        return [
            self::subscriptionsEntry(),
            self::paymentsEntry(),
            self::withdrawalsEntry(),
        ];
    }

    private static function contentTabSchema(): array
    {
        return [
            self::contentSetsEntry(),
            self::quizzesEntry(),
            self::topicsEntry(),
            self::rankingsEntry(),
        ];
    }

    private static function securityTabSchema(): array
    {
        return [
            self::socialAccountsEntry(),
            self::loginEventsEntry(),
        ];
    }

    private static function devicesTabSchema(): array
    {
        return [
            self::devicesEntry(),
        ];
    }

    private static function activityTabSchema(): array
    {
        return [
            self::searchesEntry(),
            self::activityEntry(),
            self::supportTicketsEntry(),
        ];
    }

    private static function auditTabSchema(): array
    {
        return [
            self::userAuditEntry(),
            self::auditEntry(),
        ];
    }

    private static function subscriptionsEntry(): Section
    {
        return Section::make(__('admin.users.recent_subscriptions'))
            ->icon('heroicon-o-sparkles')
            ->visible(fn (): bool => self::canViewPayments())
            ->schema([
                RepeatableEntry::make('recent_subscriptions_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_subscriptions_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('billing'))
                    ->table([
                        TableColumn::make(__('billing.plan')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.source')),
                        TableColumn::make(__('admin.fields.ends_at')),
                    ])
                    ->schema([
                        TextEntry::make('plan')->placeholder('-'),
                        TextEntry::make('status')->icon('heroicon-o-check-circle')->badge(),
                        TextEntry::make('source')->icon('heroicon-o-arrow-right-circle')->placeholder('-'),
                        TextEntry::make('ends_at')->icon('heroicon-o-clock')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function paymentsEntry(): Section
    {
        return Section::make(__('admin.users.recent_payments'))
            ->icon('heroicon-o-banknotes')
            ->visible(fn (): bool => self::canViewPayments())
            ->schema([
                RepeatableEntry::make('recent_payments_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_payments_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('billing'))
                    ->table([
                        TableColumn::make(__('admin.fields.code')),
                        TableColumn::make(__('billing.provider')),
                        TableColumn::make(__('billing.amount')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('code')->icon('heroicon-o-hashtag'),
                        TextEntry::make('provider')->icon('heroicon-o-credit-card')->placeholder('-'),
                        TextEntry::make('amount')->icon('heroicon-o-banknotes'),
                        TextEntry::make('status')->icon('heroicon-o-check-circle')->badge(),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function withdrawalsEntry(): Section
    {
        return Section::make(__('admin.users.recent_withdrawals'))
            ->icon('heroicon-o-arrow-trending-down')
            ->visible(fn (): bool => self::canViewWithdrawals())
            ->schema([
                RepeatableEntry::make('recent_withdrawals_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_withdrawals_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('billing'))
                    ->table([
                        TableColumn::make(__('admin.fields.code')),
                        TableColumn::make(__('billing.amount')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.destination')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('code')->icon('heroicon-o-hashtag'),
                        TextEntry::make('amount')->icon('heroicon-o-banknotes'),
                        TextEntry::make('status')->icon('heroicon-o-check-circle')->badge(),
                        TextEntry::make('destination')->icon('heroicon-o-map-pin')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function contentSetsEntry(): Section
    {
        return Section::make(__('admin.users.recent_content_sets'))
            ->icon('heroicon-o-play-circle')
            ->schema([
                RepeatableEntry::make('recent_content_sets_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_content_sets_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('content'))
                    ->table([
                        TableColumn::make(__('admin.fields.title')),
                        TableColumn::make(__('admin.fields.type')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('title')->icon('heroicon-o-document-text')->placeholder('-'),
                        TextEntry::make('type')->icon('heroicon-o-tag')->placeholder('-'),
                        TextEntry::make('description')->icon('heroicon-o-bars-3-bottom-left')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function quizzesEntry(): Section
    {
        return Section::make(__('admin.users.recent_quizzes'))
            ->icon('heroicon-o-academic-cap')
            ->schema([
                RepeatableEntry::make('recent_quizzes_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_quizzes_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('content'))
                    ->table([
                        TableColumn::make(__('admin.fields.name')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('name')->icon('heroicon-o-academic-cap')->placeholder('-'),
                        TextEntry::make('status')->icon('heroicon-o-check-circle')->badge(),
                        TextEntry::make('description')->icon('heroicon-o-bars-3-bottom-left')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function topicsEntry(): Section
    {
        return Section::make(__('admin.users.recent_topics'))
            ->icon('heroicon-o-book-open')
            ->schema([
                RepeatableEntry::make('recent_topics_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_topics_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('content'))
                    ->table([
                        TableColumn::make(__('admin.fields.name')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('name')->icon('heroicon-o-book-open')->placeholder('-'),
                        TextEntry::make('status')->icon('heroicon-o-check-circle')->badge(),
                        TextEntry::make('description')->icon('heroicon-o-bars-3-bottom-left')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function rankingsEntry(): Section
    {
        return Section::make(__('admin.users.recent_rankings'))
            ->icon('heroicon-o-trophy')
            ->schema([
                RepeatableEntry::make('recent_rankings_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_rankings_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('content'))
                    ->table([
                        TableColumn::make(__('admin.fields.type')),
                        TableColumn::make(__('admin.fields.value')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('type')->icon('heroicon-o-tag')->placeholder('-'),
                        TextEntry::make('value')->icon('heroicon-o-trophy')->placeholder('-'),
                        TextEntry::make('description')->icon('heroicon-o-clock')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function socialAccountsEntry(): Section
    {
        return Section::make(__('admin.users.social_accounts'))
            ->icon('heroicon-o-globe-alt')
            ->schema([
                RepeatableEntry::make('social_accounts_feed')
                    ->state(fn (User $record): array => $record->getAttribute('social_accounts_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('security'))
                    ->table([
                        TableColumn::make(__('billing.provider')),
                        TableColumn::make(__('admin.fields.email')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('provider')->icon('heroicon-o-globe-alt')->placeholder('-'),
                        TextEntry::make('email')->icon('heroicon-o-envelope')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function devicesEntry(): Section
    {
        return Section::make(__('admin.users.recent_devices'))
            ->icon('heroicon-o-computer-desktop')
            ->schema([
                RepeatableEntry::make('recent_devices_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_devices_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('security'))
                    ->table([
                        TableColumn::make(__('admin.fields.device')),
                        TableColumn::make(__('admin.fields.browser')),
                        TableColumn::make(__('admin.fields.platform')),
                        TableColumn::make(__('admin.fields.ip_address')),
                        TableColumn::make(__('admin.fields.location')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.last_used_at')),
                    ])
                    ->schema([
                        TextEntry::make('device')->icon('heroicon-o-computer-desktop')->placeholder('-'),
                        TextEntry::make('browser')->icon('heroicon-o-globe-alt')->placeholder('-'),
                        TextEntry::make('platform')->icon('heroicon-o-device-phone-mobile')->placeholder('-'),
                        TextEntry::make('ip_address')->icon('heroicon-o-finger-print')->placeholder('-'),
                        TextEntry::make('location')->icon('heroicon-o-map-pin')->placeholder('-'),
                        TextEntry::make('status')
                            ->icon('heroicon-o-check-circle')
                            ->badge()
                            ->color(fn (?string $state): string => $state === __('admin.users.status_current') ? 'primary' : 'success'),
                        TextEntry::make('last_used_at')->icon('heroicon-o-clock')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function auditEntry(): Section
    {
        return Section::make(__('admin.users.audit_section'))
            ->icon('heroicon-o-clipboard-document-list')
            ->schema([
                RepeatableEntry::make('recent_admin_audit_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_admin_audit_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('audit'))
                    ->table([
                        TableColumn::make(__('admin.fields.actor')),
                        TableColumn::make(__('admin.fields.action')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.audit.changes')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('actor')->icon('heroicon-o-user-circle')->placeholder('-'),
                        TextEntry::make('action')->icon('heroicon-o-bolt')->badge()->placeholder('-'),
                        TextEntry::make('summary')->icon('heroicon-o-document-text')->placeholder('-'),
                        TextEntry::make('changes')->icon('heroicon-o-arrows-right-left')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function userAuditEntry(): Section
    {
        return Section::make(__('admin.users.user_audit_section'))
            ->icon('heroicon-o-list-bullet')
            ->schema([
                RepeatableEntry::make('recent_user_audit_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_user_audit_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('user_audit'))
                    ->table([
                        TableColumn::make(__('admin.fields.action')),
                        TableColumn::make(__('admin.fields.actor')),
                        TableColumn::make(__('admin.fields.method')),
                        TableColumn::make(__('admin.fields.path')),
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('action')->icon('heroicon-o-bolt')->badge()->placeholder('-'),
                        TextEntry::make('actor')->icon('heroicon-o-user-circle')->badge()->color('warning')->placeholder('-'),
                        TextEntry::make('method')->icon('heroicon-o-arrows-right-left')->placeholder('-'),
                        TextEntry::make('path')->icon('heroicon-o-link')->placeholder('-'),
                        TextEntry::make('status_code')->icon('heroicon-o-check-circle')->badge()->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function loginEventsEntry(): Section
    {
        return Section::make(__('admin.users.recent_login_events'))
            ->icon('heroicon-o-key')
            ->schema([
                RepeatableEntry::make('recent_login_events_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_login_events_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('security'))
                    ->table([
                        TableColumn::make(__('admin.fields.status')),
                        TableColumn::make(__('admin.fields.email')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.fields.created_at')),
                    ])
                    ->schema([
                        TextEntry::make('status')
                            ->icon('heroicon-o-check-circle')
                            ->badge()
                            ->color(fn (?string $state): string => $state === __('admin.users.status_failed') ? 'danger' : 'success'),
                        TextEntry::make('email')->icon('heroicon-o-envelope')->placeholder('-'),
                        TextEntry::make('description')->icon('heroicon-o-document-text')->placeholder('-'),
                        TextEntry::make('created_at')->icon('heroicon-o-calendar-days')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function searchesEntry(): Section
    {
        return Section::make(__('admin.users.recent_searches'))
            ->icon('heroicon-o-magnifying-glass')
            ->visible(fn (): bool => self::canViewAudit())
            ->schema([
                RepeatableEntry::make('recent_searches_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_searches_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('activity'))
                    ->table([
                        TableColumn::make(__('admin.fields.query')),
                        TableColumn::make(__('admin.fields.locale')),
                        TableColumn::make(__('admin.fields.last_used_at')),
                    ])
                    ->schema([
                        TextEntry::make('query')->icon('heroicon-o-magnifying-glass')->placeholder('-'),
                        TextEntry::make('locale')->icon('heroicon-o-language')->placeholder('-'),
                        TextEntry::make('last_used_at')->icon('heroicon-o-clock')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function activityEntry(): Section
    {
        return Section::make(__('admin.users.recent_activity'))
            ->icon('heroicon-o-chart-bar')
            ->visible(fn (): bool => self::canViewAudit())
            ->schema([
                RepeatableEntry::make('recent_activity_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_activity_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('activity'))
                    ->table([
                        TableColumn::make(__('admin.fields.period')),
                        TableColumn::make(__('admin.fields.description')),
                        TableColumn::make(__('admin.fields.value')),
                    ])
                    ->schema([
                        TextEntry::make('period')->icon('heroicon-o-calendar-days')->date('d.m.Y')->placeholder('-'),
                        TextEntry::make('description')->icon('heroicon-o-document-text')->placeholder('-'),
                        TextEntry::make('value')->icon('heroicon-o-chart-bar')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function supportTicketsEntry(): Section
    {
        return Section::make(__('admin.users.recent_support_tickets'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->visible(fn (): bool => self::canViewSupport())
            ->schema([
                RepeatableEntry::make('recent_support_tickets_feed')
                    ->state(fn (User $record): array => $record->getAttribute('recent_support_tickets_feed') ?? [])
                    ->hiddenLabel()
                    ->placeholder(self::emptyState('activity'))
                    ->table([
                        TableColumn::make(__('support.fields.number')),
                        TableColumn::make(__('support.fields.subject')),
                        TableColumn::make(__('support.fields.status')),
                        TableColumn::make(__('support.fields.last_message_at')),
                    ])
                    ->schema([
                        TextEntry::make('number')->icon('heroicon-o-hashtag')->placeholder('-'),
                        TextEntry::make('subject')->icon('heroicon-o-chat-bubble-left-right')->placeholder('-'),
                        TextEntry::make('status')->icon('heroicon-o-check-circle')->badge(),
                        TextEntry::make('last_message_at')->icon('heroicon-o-clock')->dateTime('d.m.Y H:i')->placeholder('-'),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function statCard(string $title, string $name, Closure $state, bool|Closure $visible = true, ?string $icon = null): Section
    {
        return Section::make($title)
            ->icon($icon)
            ->extraAttributes(['class' => 'admin-user-kpi'])
            ->visible($visible)
            ->schema([
                TextEntry::make($name)
                    ->hiddenLabel()
                    ->state($state)
                    ->size('xl')
                    ->weight('semibold')
                    ->placeholder('-'),
            ]);
    }

    private static function emptyState(string $section): string
    {
        return __('admin.users.empty_states.'.$section);
    }

    private static function formatNumber(mixed $value, ?string $suffix = null): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        $formatted = number_format((float) $value, 0, '.', ' ');

        return filled($suffix) ? $formatted.' '.$suffix : $formatted;
    }

    private static function canViewBilling(): bool
    {
        return self::canViewPayments() || self::canViewWithdrawals();
    }

    private static function canViewPayments(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.payments_view')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.payments_manage')) ?? false);
    }

    private static function canViewWithdrawals(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.withdrawals_view')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.withdrawals_manage')) ?? false);
    }

    private static function canViewContent(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.content_moderate')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.content_manage')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.games_manage')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.library_manage')) ?? false);
    }

    private static function canViewAudit(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.audit_view')) ?? false);
    }

    private static function canViewSupport(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.support_view')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.support_reply')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.support_assign')) ?? false);
    }
}

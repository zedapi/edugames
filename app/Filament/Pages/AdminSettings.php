<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Admin\AdminSettingsService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

class AdminSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $slug = 'settings';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 60;

    protected string $view = 'filament.pages.admin-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(app(AdminSettingsService::class)->formData());
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.settings_manage')) ?? false);
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.settings');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.system');
    }

    public function getTitle(): string
    {
        return __('admin.navigation.settings');
    }

    public function getHeading(): string
    {
        return __('admin.settings.heading');
    }

    public function getSubheading(): ?string
    {
        return __('admin.settings.subheading');
    }

    public function getPageClasses(): array
    {
        return ['fi-page-admin-settings'];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make(__('admin.settings.tabs_label'))
                    ->contained(false)
                    ->persistTabInQueryString('settings-tab')
                    ->tabs([
                        Tab::make(__('admin.settings.tabs.social'))
                            ->icon('heroicon-o-globe-alt')
                            ->schema([
                                Section::make(__('admin.settings.tabs.social'))
                                    ->icon('heroicon-o-globe-alt')
                                    ->description(__('admin.settings.social.description'))
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('social.telegram_url')
                                            ->label(__('admin.settings.social.telegram_url'))
                                            ->prefixIcon('heroicon-o-paper-airplane')
                                            ->placeholder('https://t.me/...')
                                            ->url()
                                            ->maxLength(255),
                                        TextInput::make('social.instagram_url')
                                            ->label(__('admin.settings.social.instagram_url'))
                                            ->prefixIcon('heroicon-o-camera')
                                            ->placeholder('https://instagram.com/...')
                                            ->url()
                                            ->maxLength(255),
                                        TextInput::make('social.facebook_url')
                                            ->label(__('admin.settings.social.facebook_url'))
                                            ->prefixIcon('heroicon-o-users')
                                            ->placeholder('https://facebook.com/...')
                                            ->url()
                                            ->maxLength(255),
                                        TextInput::make('social.youtube_url')
                                            ->label(__('admin.settings.social.youtube_url'))
                                            ->prefixIcon('heroicon-o-play-circle')
                                            ->placeholder('https://youtube.com/...')
                                            ->url()
                                            ->maxLength(255),
                                        TextInput::make('social.x_url')
                                            ->label(__('admin.settings.social.x_url'))
                                            ->prefixIcon('heroicon-o-hashtag')
                                            ->placeholder('https://x.com/...')
                                            ->url()
                                            ->maxLength(255),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.security'))
                            ->icon('heroicon-o-shield-check')
                            ->schema([
                                Section::make(__('admin.settings.tabs.security'))
                                    ->icon('heroicon-o-shield-check')
                                    ->description(__('admin.settings.security.description'))
                                    ->columns(2)
                                    ->schema([
                                        Toggle::make('security.frontend_enabled')
                                            ->label(__('admin.settings.security.frontend_enabled'))
                                            ->helperText(__('admin.settings.security.frontend_enabled_help'))
                                            ->inline(false),
                                        Toggle::make('security.registration_enabled')
                                            ->label(__('admin.settings.security.registration_enabled'))
                                            ->helperText(__('admin.settings.security.registration_enabled_help'))
                                            ->inline(false)
                                            ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                                            ->default(true),
                                        Toggle::make('security.organizations_enabled')
                                            ->label(__('admin.settings.security.organizations_enabled'))
                                            ->helperText(__('admin.settings.security.organizations_enabled_help'))
                                            ->inline(false)
                                            ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                                            ->default(false),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.contact'))
                            ->icon('heroicon-o-envelope')
                            ->schema([
                                Section::make(__('admin.settings.tabs.contact'))
                                    ->icon('heroicon-o-envelope')
                                    ->description(__('admin.settings.contact.description'))
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('contact.public_email')
                                            ->label(__('admin.settings.contact.public_email'))
                                            ->helperText(__('admin.settings.contact.public_email_help'))
                                            ->email()
                                            ->maxLength(190),
                                        TextInput::make('contact.inbox_email')
                                            ->label(__('admin.settings.contact.inbox_email'))
                                            ->helperText(__('admin.settings.contact.inbox_email_help'))
                                            ->email()
                                            ->maxLength(190),
                                        TextInput::make('contact.telegram_handle')
                                            ->label(__('admin.settings.contact.telegram_handle'))
                                            ->placeholder('@edugamesuz')
                                            ->maxLength(33),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.games'))
                            ->icon('heroicon-o-puzzle-piece')
                            ->schema([
                                Section::make(__('admin.settings.tabs.games'))
                                    ->icon('heroicon-o-puzzle-piece')
                                    ->schema([
                                        Toggle::make('games.multiplayer_plus_only')
                                            ->label(__('admin.settings.games.multiplayer_plus_only'))
                                            ->inline(false),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.referral'))
                            ->icon('heroicon-o-user-group')
                            ->schema([
                                Section::make(__('admin.settings.referral.credits_section'))
                                    ->icon('heroicon-o-gift')
                                    ->description(__('admin.settings.referral.credits_hint'))
                                    ->schema([
                                        TextInput::make('referral.credits_worksheet')
                                            ->label(__('admin.settings.referral.credits_worksheet'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(100),
                                        TextInput::make('referral.credits_math_crossword')
                                            ->label(__('admin.settings.referral.credits_math_crossword'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(100),
                                        TextInput::make('referral.credits_crossword')
                                            ->label(__('admin.settings.referral.credits_crossword'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(100),
                                        TextInput::make('referral.credits_topic')
                                            ->label(__('admin.settings.referral.credits_topic'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(100),
                                        TextInput::make('referral.credits_game_set')
                                            ->label(__('admin.settings.referral.credits_game_set'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(100),
                                    ]),
                                Section::make(__('admin.settings.referral.plus_section'))
                                    ->icon('heroicon-o-star')
                                    ->description(__('admin.settings.referral.plus_hint'))
                                    ->schema([
                                        TextInput::make('referral.plus_interval')
                                            ->label(__('admin.settings.referral.plus_interval'))
                                            ->numeric()
                                            ->minValue(1)
                                            ->maxValue(100),
                                        TextInput::make('referral.plus_days')
                                            ->label(__('admin.settings.referral.plus_days'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(365),
                                        TextInput::make('referral.invitee_credits')
                                            ->label(__('admin.settings.referral.invitee_credits'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(100),
                                        TextInput::make('referral.max_qualified_per_day')
                                            ->label(__('admin.settings.referral.max_qualified_per_day'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(1000),
                                        TextInput::make('referral.max_qualified_total')
                                            ->label(__('admin.settings.referral.max_qualified_total'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->maxValue(10000),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.telegram'))
                            ->icon('heroicon-o-paper-airplane')
                            ->schema([
                                Section::make(__('admin.settings.tabs.telegram'))
                                    ->icon('heroicon-o-paper-airplane')
                                    ->description(__('admin.settings.telegram.description'))
                                    ->columns(2)
                                    ->schema([
                                        Toggle::make('telegram.enabled')
                                            ->label(__('admin.settings.telegram.enabled'))
                                            ->helperText(__('admin.settings.telegram.enabled_help'))
                                            ->columnSpanFull(),
                                        TextInput::make('telegram.bot_username')
                                            ->label(__('admin.settings.telegram.bot_username'))
                                            ->helperText(__('admin.settings.telegram.bot_username_help'))
                                            ->placeholder('@EduGamesBot')
                                            ->maxLength(33),
                                        TextInput::make('telegram.bot_token')
                                            ->label(__('admin.settings.telegram.bot_token'))
                                            ->helperText(fn (): string => __(
                                                $this->data['telegram']['bot_token_set'] ?? false
                                                    ? 'admin.settings.telegram.bot_token_set_help'
                                                    : 'admin.settings.telegram.bot_token_missing_help'
                                            ))
                                            ->password()
                                            ->revealable()
                                            ->autocomplete('new-password')
                                            ->maxLength(255),
                                        TextInput::make('telegram.webhook_secret')
                                            ->label(__('admin.settings.telegram.webhook_secret'))
                                            ->helperText(fn (): string => __(
                                                $this->data['telegram']['webhook_secret_set'] ?? false
                                                    ? 'admin.settings.telegram.webhook_secret_set_help'
                                                    : 'admin.settings.telegram.webhook_secret_missing_help'
                                            ))
                                            ->password()
                                            ->revealable()
                                            ->autocomplete('new-password')
                                            ->maxLength(256),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.payments'))
                            ->icon('heroicon-o-credit-card')
                            ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                            ->schema([
                                Section::make(__('admin.settings.tabs.payments'))
                                    ->icon('heroicon-o-credit-card')
                                    ->description(__('admin.settings.payments.description'))
                                    ->schema([
                                        Toggle::make('payments.rail_order_by_country_enabled')
                                            ->label(__('admin.settings.payments.rail_order_by_country_enabled'))
                                            ->helperText(__('admin.settings.payments.rail_order_by_country_enabled_help'))
                                            ->inline(false),
                                        Toggle::make('payments.country_priced_pricing_page_enabled')
                                            ->label(__('admin.settings.payments.country_priced_pricing_page_enabled'))
                                            ->helperText(__('admin.settings.payments.country_priced_pricing_page_enabled_help'))
                                            ->inline(false),
                                    ]),
                            ]),
                        Tab::make(__('admin.settings.tabs.ai'))
                            ->icon('heroicon-o-sparkles')
                            ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                            ->schema([
                                Section::make(__('admin.settings.tabs.ai'))
                                    ->icon('heroicon-o-sparkles')
                                    ->description(__('admin.settings.ai.description').' '.__('admin.settings.ai.runtime_note'))
                                    ->schema([
                                        Toggle::make('ai.generation_enabled')
                                            ->label(__('admin.settings.ai.generation_enabled'))
                                            ->helperText(__('admin.settings.ai.generation_enabled_help'))
                                            ->inline(false)
                                            ->default(true),
                                        Select::make('ai.openai_model')
                                            ->label(__('admin.settings.ai.openai_model'))
                                            ->validationAttribute(__('admin.settings.ai.openai_model'))
                                            ->helperText(__('admin.settings.ai.openai_model_help'))
                                            ->options(array_combine(AdminSettingsService::OPENAI_MODELS, AdminSettingsService::OPENAI_MODELS))
                                            ->native(false)
                                            ->selectablePlaceholder(false)
                                            ->required(),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public function save(): void
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User, 403);

        $changed = app(AdminSettingsService::class)->save(
            $this->form->getState(),
            $actor,
        );

        $this->form->fill(app(AdminSettingsService::class)->formData());

        $notification = Notification::make()
            ->title($changed > 0 ? __('admin.settings.saved_title') : __('admin.settings.no_changes_title'));

        if ($changed > 0) {
            $notification->success();
        } else {
            $notification->warning();
        }

        $notification->send();
    }
}

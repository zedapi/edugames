<?php

namespace App\Filament\Resources\Notifications\Schemas;

use App\Enums\EmailNotificationCategory;
use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\Notification;
use App\Rules\SafeNotificationLink;
use App\Services\Notifications\BroadcastSendBudget;
use App\Services\Notifications\EmailNotificationDeliveryService;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class NotificationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.recipients'))
                    ->icon('heroicon-o-users')
                    ->columns(2)
                    ->schema([
                        Select::make('recipient_mode')
                            ->label(__('admin.notifications.recipient_mode'))
                            ->prefixIcon('heroicon-o-users')
                            ->options(NotificationResource::availableRecipientModeOptions())
                            ->default('broadcast')
                            ->required()
                            ->native(false)
                            ->live(debounce: 500)
                            ->visibleOn('create'),
                        Select::make('recipient_user_id')
                            ->label(__('admin.notifications.recipient_user'))
                            ->prefixIcon('heroicon-o-user-circle')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => NotificationResource::recipientUserSearchResults($search))
                            ->getOptionLabelUsing(fn (int|string|null $value): ?string => NotificationResource::recipientUserOptionLabel($value))
                            ->native(false)
                            ->live(debounce: 500)
                            ->required(fn (Get $get): bool => $get('recipient_mode') === 'user')
                            ->visible(fn (Get $get): bool => $get('recipient_mode') === 'user')
                            ->visibleOn('create'),
                        Placeholder::make('recipient_mode_current')
                            ->label(__('admin.notifications.recipient_mode'))
                            ->visibleOn('edit')
                            ->content(fn (?Notification $record): string => $record
                                ? NotificationResource::recipientModeLabel(NotificationResource::audienceMode($record))
                                : '-'),
                        Placeholder::make('recipient_user_current')
                            ->label(__('admin.notifications.recipient_user'))
                            ->visibleOn('edit')
                            ->visible(fn (?Notification $record): bool => $record instanceof Notification
                                && NotificationResource::audienceMode($record) === 'user')
                            ->content(fn (?Notification $record): string => $record
                                ? (NotificationResource::recipientUserLabel($record) ?: '-')
                                : '-'),
                        Placeholder::make('recipient_preview')
                            ->label(__('admin.notifications.recipients_count'))
                            ->content(fn (Get $get, ?Notification $record): string => number_format(
                                $record
                                    ? NotificationResource::activeRecipientsCount($record)
                                    : NotificationResource::recipientPreviewCount(
                                        (string) ($get('recipient_mode') ?: 'broadcast'),
                                        filled($get('recipient_user_id')) ? (int) $get('recipient_user_id') : null,
                                    ),
                            ))
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.sections.content'))
                    ->icon('heroicon-o-bell-alert')
                    ->columns(2)
                    ->schema([
                        Select::make('template_key')
                            ->label(__('admin.notifications.template'))
                            ->prefixIcon('heroicon-o-rectangle-group')
                            ->options(NotificationResource::templateOptions())
                            ->default('general')
                            ->required()
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(fn (Set $set, ?string $state): mixed => $set('type', NotificationResource::templateDefaultType($state))),
                        Select::make('type')
                            ->label(__('admin.fields.type'))
                            ->prefixIcon('heroicon-o-tag')
                            ->options(NotificationResource::typeOptions())
                            ->default(NotificationResource::templateDefaultType('general'))
                            ->required()
                            ->native(false),
                        TextInput::make('title')
                            ->label(__('admin.fields.title'))
                            ->prefixIcon('heroicon-o-bell-alert')
                            ->required()
                            ->maxLength(255)
                            ->disabled(fn (?Notification $record): bool => filled($record?->message_key)),
                        TextInput::make('link')
                            ->label(__('admin.fields.link'))
                            ->prefixIcon('heroicon-o-link')
                            ->rules([new SafeNotificationLink])
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Toggle::make('browser_push_enabled')
                            ->label(__('admin.notifications.browser_push'))
                            ->helperText(__('admin.notifications.browser_push_help'))
                            ->default(false)
                            ->inline(false)
                            ->columnSpanFull()
                            ->visibleOn('create'),
                        Toggle::make('email_enabled')
                            ->label(__('admin.notifications.email'))
                            ->helperText(fn (): string => match (true) {
                                EmailNotificationDeliveryService::isEnabled() => __('admin.notifications.email_help'),
                                ! EmailNotificationDeliveryService::isReady() => __('admin.notifications.email_not_ready_help'),
                                default => __('admin.notifications.email_disabled_help'),
                            })
                            ->default(false)
                            ->disabled(fn (): bool => ! EmailNotificationDeliveryService::isEnabled())
                            ->live()
                            ->inline(false)
                            ->visible(fn (string $operation): bool => $operation === 'create'
                                && ! EmailNotificationDeliveryService::isFrozen()),
                        Select::make('email_category')
                            ->label(__('admin.notifications.email_category'))
                            ->prefixIcon('heroicon-o-envelope')
                            ->options(NotificationResource::emailCategoryOptions())
                            ->default(EmailNotificationCategory::Updates->value)
                            ->helperText(__('admin.notifications.email_category_help'))
                            ->required(fn (Get $get): bool => (bool) $get('email_enabled'))
                            // One closure: visibleOn() replaces visible(), so
                            // chaining the two would drop the toggle condition.
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'create'
                                && ! EmailNotificationDeliveryService::isFrozen()
                                && (bool) $get('email_enabled'))
                            ->native(false)
                            ->live(),
                        // The count is the preference-filtered audience, not the
                        // in-app one: unsubscribes differ from category to category.
                        Placeholder::make('email_preview')
                            ->label(__('admin.notifications.email_recipients_count'))
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'create'
                                && ! EmailNotificationDeliveryService::isFrozen()
                                && (bool) $get('email_enabled'))
                            ->content(fn (Get $get): string => number_format(
                                NotificationResource::emailRecipientPreviewCount(
                                    (string) ($get('recipient_mode') ?: 'broadcast'),
                                    filled($get('recipient_user_id')) ? (int) $get('recipient_user_id') : null,
                                    (string) ($get('email_category') ?: EmailNotificationCategory::Updates->value),
                                ),
                            )),
                        // The audience is not the same as what leaves today: the
                        // warm-up ceiling decides how much of it actually sends.
                        Placeholder::make('email_budget')
                            ->label(__('admin.notifications.email_budget'))
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'create'
                                && ! EmailNotificationDeliveryService::isFrozen()
                                && (bool) $get('email_enabled'))
                            ->content(fn (): string => __('admin.notifications.email_budget_value', [
                                'remaining' => number_format(app(BroadcastSendBudget::class)->remainingToday()),
                                'daily' => number_format(app(BroadcastSendBudget::class)->dailyLimit()),
                                'rate' => number_format(app(BroadcastSendBudget::class)->perMinuteLimit()),
                            ])),
                        Placeholder::make('email_enabled_current')
                            ->label(__('admin.notifications.email'))
                            ->content(fn (?Notification $record): string => data_get($record?->params, 'delivery.email', false)
                                ? __('admin.notifications.email_enabled_state', [
                                    'category' => EmailNotificationCategory::normalize(
                                        data_get($record?->params, 'delivery.email_category'),
                                    )->label(),
                                ])
                                : __('admin.notifications.email_disabled_state'))
                            ->visibleOn('edit'),
                        Placeholder::make('browser_push_enabled_current')
                            ->label(__('admin.notifications.browser_push'))
                            ->content(fn (?Notification $record): string => data_get($record?->params, 'delivery.browser_push', false)
                                ? __('admin.notifications.browser_push_enabled')
                                : __('admin.notifications.browser_push_disabled'))
                            ->visibleOn('edit'),
                        RichEditor::make('message')
                            ->label(__('admin.fields.message'))
                            ->helperText(fn (Get $get): ?string => $get('recipient_mode') === 'broadcast'
                                ? __('admin.notifications.broadcast_greeting_help')
                                : null)
                            ->required()
                            ->disabled(fn (?Notification $record): bool => filled($record?->message_key))
                            ->toolbarButtons(NotificationResource::editorToolbar())
                            ->extraInputAttributes(['style' => 'min-height: 18rem'])
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

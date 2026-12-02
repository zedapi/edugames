<?php

namespace App\Filament\Resources\SupportTickets;

use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Models\AiSupportAttempt;
use App\Models\AiSupportRun;
use App\Models\AiSupportSession;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Support\SupportTicketService;
use App\Support\AdminIcon;
use App\Support\Localization;
use App\Support\UploadPolicy;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class SupportTicketResource extends Resource
{
    protected static ?string $model = SupportTicket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 10;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('number')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('support.fields.number')))
                    ->icon('heroicon-o-hashtag')
                    ->searchable()
                    ->copyable()
                    ->placeholder('-'),
                TextColumn::make('subject')
                    ->label(AdminIcon::label('heroicon-o-chat-bubble-left-right', __('support.fields.subject')))
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->searchable()
                    ->wrap()
                    ->limit(70),
                TextColumn::make('user.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('support.fields.requester')))
                    ->icon('heroicon-o-user-circle')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('category')
                    ->label(AdminIcon::label('heroicon-o-tag', __('support.fields.category')))
                    ->icon('heroicon-o-tag')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('support.categories.'.$state))
                    ->color('gray'),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('support.fields.status')))
                    ->icon('heroicon-o-check-circle')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('support.statuses.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        SupportTicket::STATUS_ANSWERED, SupportTicket::STATUS_RESOLVED => 'success',
                        SupportTicket::STATUS_WAITING_USER => 'warning',
                        SupportTicket::STATUS_CLOSED, SupportTicket::STATUS_REJECTED => 'gray',
                        default => 'info',
                    }),
                TextColumn::make('aiSession.state')
                    ->label(AdminIcon::label('heroicon-o-sparkles', __('support.ai.column')))
                    ->badge()
                    ->placeholder('-')
                    ->formatStateUsing(fn (?string $state, SupportTicket $record): string => __('support.ai.states.'.self::aiStateKey($record)))
                    ->color(fn (?string $state, SupportTicket $record): string => match (self::aiStateKey($record)) {
                        'live' => 'info',
                        'resolved' => 'success',
                        'handed_off' => 'warning',
                        default => 'gray',
                    })
                    ->toggleable(),
                TextColumn::make('assignedAdmin.name')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('support.fields.assigned_to')))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('last_message_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('support.fields.last_message_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('last_message_at', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->poll('10s')
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('support.fields.status')))
                    ->options(self::statusOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('status_key', SupportTicket::statusKey((string) $data['value']))
                        : $query),
                SelectFilter::make('category')
                    ->label(AdminIcon::label('heroicon-o-tag', __('support.fields.category')))
                    ->options(self::categoryOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('category_key', SupportTicket::categoryKey((string) $data['value']))
                        : $query),
                SelectFilter::make('assigned_admin_id')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('support.fields.assigned_to')))
                    ->options(fn (): array => app(SupportTicketService::class)
                        ->staffUsers()
                        ->mapWithKeys(fn (User $user): array => [$user->getKey() => $user->name])
                        ->all()),
            ])
            ->recordActionsColumnLabel(AdminIcon::label('heroicon-o-bolt', __('support.actions_column_title')))
            ->recordActionsAlignment('center')
            ->recordActions([
                ActionGroup::make([
                    Action::make('open')
                        ->label(__('support.open_ticket'))
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->url(fn (SupportTicket $record): string => Localization::configuredAbsoluteUrl(Localization::path('/support/'.$record->public_id)))
                        ->openUrlInNewTab(),
                    Action::make('reply')
                        ->label(__('support.send_reply'))
                        ->icon('heroicon-o-paper-airplane')
                        ->visible(fn (SupportTicket $record): bool => (Auth::user()?->can('reply', $record) ?? false)
                            && (Auth::user()?->hasAdminPermission(config('admin.permissions.support_reply')) ?? false))
                        ->slideOver()
                        ->modalWidth(Width::FiveExtraLarge)
                        ->modalSubmitActionLabel(__('support.send_reply'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->form([
                            Textarea::make('message')
                                ->label(__('support.fields.message'))
                                ->rows(6)
                                ->maxLength(5000)
                                ->required(fn (Get $get): bool => blank($get('attachments')))
                                ->helperText(__('support.validation.message_required')),
                            FileUpload::make('attachments')
                                ->label(__('support.fields.attachments'))
                                ->acceptedFileTypes((array) config('support.attachments.mimetypes', []))
                                ->maxSize(self::adminAttachmentMaxSizeKb())
                                ->helperText(__('support.attachment_hint', [
                                    'count' => (int) config('support.attachments.max_files', 5),
                                    'size' => self::configuredAttachmentSizeLabel(),
                                ]).' '.__('support.image_auto_optimized'))
                                ->multiple()
                                ->maxFiles((int) config('support.attachments.max_files', 5))
                                ->storeFiles(false)
                                ->appendFiles()
                                ->imageEditor()
                                ->imageResizeMode('contain')
                                ->imageResizeTargetWidth(2400)
                                ->imageResizeTargetHeight(2400)
                                ->imageResizeUpscale(false)
                                ->columnSpanFull(),
                        ])
                        ->action(function (SupportTicket $record, array $data): void {
                            app(SupportTicketService::class)->reply(Auth::user(), $record, $data, true);
                        }),
                    Action::make('ai_draft')
                        ->label(__('support.ai.draft_action'))
                        ->icon('heroicon-o-sparkles')
                        ->visible(fn (SupportTicket $record): bool => (bool) ($record->has_ai_draft ?? false)
                            && (Auth::user()?->can('reply', $record) ?? false)
                            && (Auth::user()?->hasAdminPermission(config('admin.permissions.support_reply')) ?? false))
                        ->slideOver()
                        ->modalWidth(Width::FiveExtraLarge)
                        ->modalDescription(__('support.ai.draft_hint'))
                        ->modalSubmitActionLabel(__('support.send_reply'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->fillForm(fn (SupportTicket $record): array => [
                            'draft_id' => self::latestAiDraft($record)?->getKey(),
                            'message' => self::latestAiDraftAnswer($record),
                        ])
                        ->form([
                            Hidden::make('draft_id'),
                            Textarea::make('message')
                                ->label(__('support.fields.message'))
                                ->rows(10)
                                ->maxLength(5000)
                                ->required(),
                        ])
                        ->action(function (SupportTicket $record, array $data): void {
                            $draft = $record->messages()
                                ->whereKey((int) ($data['draft_id'] ?? 0))
                                ->where('type', SupportMessage::TYPE_INTERNAL_NOTE)
                                ->where('sender_role', SupportMessage::ROLE_ASSISTANT)
                                ->first();
                            $reply = app(SupportTicketService::class)->reply(Auth::user(), $record, ['message' => $data['message']], true);

                            if ($draft instanceof SupportMessage) {
                                AiSupportAttempt::query()
                                    ->where('output_message_id', $draft->getKey())
                                    ->update(['adopted_by_message_id' => $reply->getKey()]);
                            }
                        }),
                    Action::make('ai_log')
                        ->label(__('support.ai.log.action'))
                        ->icon('heroicon-o-document-magnifying-glass')
                        ->visible(fn (SupportTicket $record): bool => $record->aiSession instanceof AiSupportSession
                            && (Auth::user()?->isSuperAdmin() ?? false))
                        ->authorize(fn (): bool => Auth::user()?->isSuperAdmin() ?? false)
                        ->slideOver()
                        ->modalWidth(Width::FiveExtraLarge)
                        ->modalHeading(__('support.ai.log.heading'))
                        ->modalDescription(__('support.ai.log.description'))
                        ->mountUsing(function (SupportTicket $record): void {
                            app(AdminAuditLogService::class)->record(
                                Auth::user(),
                                $record->user,
                                'support.ai_log_viewed',
                                null,
                                [],
                                [],
                                ['ticket_id' => (int) $record->getKey()],
                            );
                        })
                        ->modalContent(fn (SupportTicket $record) => view(
                            'filament.actions.ai-support-log',
                            ['attempts' => self::aiLog($record)],
                        ))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('admin.actions.cancel')),
                    Action::make('delete_message')
                        ->label(__('support.delete_message_action'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn (SupportTicket $record): bool => (Auth::user()?->hasAdminPermission(config('admin.permissions.support_reply')) ?? false)
                            && (int) ($record->active_messages_count ?? 0) > 0)
                        ->modalDescription(__('support.delete_message_help'))
                        ->requiresConfirmation()
                        ->modalWidth(Width::Medium)
                        ->modalSubmitActionLabel(__('support.delete_action'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->form([
                            Select::make('message_id')
                                ->label(__('support.fields.message'))
                                ->prefixIcon('heroicon-o-chat-bubble-left-right')
                                ->options(function (SupportTicket $record): array {
                                    return $record->messages()
                                        ->where('type', SupportMessage::TYPE_MESSAGE)
                                        ->whereNull('deleted_at')
                                        ->with('sender')
                                        ->latest('id')
                                        ->limit(50)
                                        ->get()
                                        ->mapWithKeys(function (SupportMessage $message): array {
                                            $sender = trim((string) ($message->sender?->name ?: __('support.unknown_sender')));
                                            $preview = Str::limit((string) $message->message, 90);

                                            return [
                                                $message->getKey() => trim($sender.' - '.$preview),
                                            ];
                                        })
                                        ->all();
                                })
                                ->required()
                                ->searchable()
                                ->native(false),
                        ])
                        ->action(function (SupportTicket $record, array $data): void {
                            $messageId = (int) ($data['message_id'] ?? 0);
                            $message = $record->messages()
                                ->where('type', SupportMessage::TYPE_MESSAGE)
                                ->whereNull('deleted_at')
                                ->findOrFail($messageId);

                            app(SupportTicketService::class)->deleteMessage(Auth::user(), $record, $message);
                        }),
                    Action::make('assign_to_me')
                        ->label(__('support.assign_to_me'))
                        ->icon('heroicon-o-user-plus')
                        ->tooltip(__('support.assign_to_me_help'))
                        ->visible(fn (SupportTicket $record): bool => Auth::user()?->can('assign', $record) ?? false)
                        ->action(function (SupportTicket $record): void {
                            app(SupportTicketService::class)->assignTo(Auth::user(), $record, Auth::user());
                        }),
                    Action::make('assign')
                        ->label(__('support.assign'))
                        ->icon('heroicon-o-user-group')
                        ->tooltip(__('support.assign_help'))
                        ->visible(fn (SupportTicket $record): bool => Auth::user()?->can('assign', $record) ?? false)
                        ->modalDescription(__('support.assign_help'))
                        ->modalWidth(Width::Medium)
                        ->modalSubmitActionLabel(__('support.assign'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->form([
                            Select::make('assigned_admin_id')
                                ->label(__('support.fields.assigned_to'))
                                ->prefixIcon('heroicon-o-shield-check')
                                ->options(fn (): array => app(SupportTicketService::class)
                                    ->assignableUsers()
                                    ->mapWithKeys(fn (User $user): array => [$user->getKey() => $user->name])
                                    ->all())
                                ->required()
                                ->searchable()
                                ->preload()
                                ->native(false),
                        ])
                        ->action(function (SupportTicket $record, array $data): void {
                            $adminId = (int) ($data['assigned_admin_id'] ?? 0);
                            $admin = $adminId > 0 ? User::query()->find($adminId) : null;

                            app(SupportTicketService::class)->assignTo(Auth::user(), $record, $admin);
                        }),
                    Action::make('reopen')
                        ->label(__('support.reopen_ticket'))
                        ->icon('heroicon-o-arrow-path')
                        ->color('success')
                        ->visible(fn (SupportTicket $record): bool => $record->isClosed()
                            && (Auth::user()?->can('reopen', $record) ?? false))
                        ->action(function (SupportTicket $record): void {
                            app(SupportTicketService::class)->reopen(Auth::user(), $record);
                        }),
                    Action::make('close')
                        ->label(__('support.close_ticket'))
                        ->icon('heroicon-o-check-circle')
                        ->color('gray')
                        ->requiresConfirmation()
                        ->modalSubmitActionLabel(__('support.close_ticket'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->visible(fn (SupportTicket $record): bool => ! $record->isClosed()
                            && (Auth::user()?->can('close', $record) ?? false))
                        ->action(function (SupportTicket $record): void {
                            app(SupportTicketService::class)->close(Auth::user(), $record);
                        }),
                    Action::make('delete_ticket')
                        ->label(__('support.delete_ticket'))
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading(__('support.confirm_delete_title'))
                        ->modalDescription(__('support.confirm_delete_text'))
                        ->modalSubmitActionLabel(__('support.confirm_delete_yes'))
                        ->modalCancelActionLabel(__('admin.actions.cancel'))
                        ->visible(fn (SupportTicket $record): bool => Auth::user()?->can('delete', $record) ?? false)
                        ->action(function (SupportTicket $record): void {
                            app(SupportTicketService::class)->delete(Auth::user(), $record);
                        }),
                ])
                    ->label(__('support.actions_column_title'))
                    ->icon('heroicon-o-ellipsis-horizontal')
                    ->button()
                    ->outlined(),
            ], position: RecordActionsPosition::AfterColumns)
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupportTickets::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['user', 'assignedAdmin', 'aiSession'])
            ->withExists([
                'messages as has_ai_draft' => fn (Builder $query) => $query
                    ->where('type', SupportMessage::TYPE_INTERNAL_NOTE)
                    ->where('sender_role', SupportMessage::ROLE_ASSISTANT),
            ])
            ->withCount([
                'messages as active_messages_count' => fn (Builder $query) => $query
                    ->where('type', SupportMessage::TYPE_MESSAGE)
                    ->whereNull('deleted_at'),
            ]);
    }

    public static function aiStateKey(SupportTicket $record): string
    {
        $session = $record->aiSession;

        if (! $session instanceof AiSupportSession) {
            return 'none';
        }

        return match (true) {
            $session->path === AiSupportSession::PATH_HUMAN_ONLY => 'human_only',
            $session->state === AiSupportSession::STATE_CLOSED => 'closed',
            $session->state === AiSupportSession::STATE_RESOLVED_BY_AI => 'resolved',
            $session->state === AiSupportSession::STATE_HUMAN_OWNED => 'handed_off',
            $session->path === AiSupportSession::PATH_SHADOW => 'shadow',
            $session->awaiting_ai_since === null => 'ai_answered',
            default => 'live',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function aiLog(SupportTicket $record): array
    {
        return AiSupportAttempt::query()
            ->where('ticket_id', $record->getKey())
            ->with(['runs' => fn ($query) => $query->orderBy('id')])
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(fn (AiSupportAttempt $attempt): array => [
                'id' => (int) $attempt->getKey(),
                'created_at' => $attempt->created_at?->format('Y-m-d H:i:s'),
                'purpose' => $attempt->purpose,
                'status' => $attempt->status,
                'reason' => $attempt->error_code ?? $attempt->superseded_reason,
                'intent' => $attempt->intent,
                'action' => $attempt->action,
                'risk' => $attempt->risk,
                'diagnostics' => $attempt->diagnostics ?? [],
                'runs' => $attempt->runs->map(fn (AiSupportRun $run): array => [
                    'model' => $run->model,
                    'http_status' => $run->http_status,
                    'stop_reason' => $run->stop_reason,
                    'error_code' => $run->error_code,
                    'latency_ms' => $run->latency_ms,
                    'input_tokens' => $run->input_tokens,
                    'cached_tokens' => $run->cache_read_input_tokens,
                    'output_tokens' => $run->output_tokens,
                    'cost_usd' => number_format($run->cost_usd_micros / 1_000_000, 6, '.', ''),
                    'output' => self::prettyJson($run->output_log),
                ])->all(),
            ])
            ->all();
    }

    private static function prettyJson(?array $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded !== false ? $encoded : null;
    }

    public static function latestAiDraft(SupportTicket $record): ?SupportMessage
    {
        return $record->messages()
            ->where('type', SupportMessage::TYPE_INTERNAL_NOTE)
            ->where('sender_role', SupportMessage::ROLE_ASSISTANT)
            ->orderByDesc('id')
            ->first();
    }

    private static function latestAiDraftAnswer(SupportTicket $record): string
    {
        $parts = explode("\n\n", (string) self::latestAiDraft($record)?->message);
        $answer = array_values(array_filter(array_slice($parts, 1), fn (string $part): bool => ! str_starts_with($part, 'Summary: ')));

        return implode("\n\n", $answer);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('support.page_title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('support.page_title');
    }

    public static function getModelLabel(): string
    {
        return __('support.ticket');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public static function statusOptions(): array
    {
        return collect(SupportTicket::statuses())
            ->mapWithKeys(fn (string $status): array => [$status => __('support.statuses.'.$status)])
            ->all();
    }

    /**
     * The admin filter must reach every stored category, including the
     * system-assigned `refund` one that `categories()` withholds from the
     * user-facing form.
     */
    public static function categoryOptions(): array
    {
        return collect(SupportTicket::allCategories())
            ->mapWithKeys(fn (string $category): array => [$category => __('support.categories.'.$category)])
            ->all();
    }

    private static function adminAttachmentMaxSizeKb(): int
    {
        return max(1, (int) config('support.attachments.max_size_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB));
    }

    private static function configuredAttachmentSizeLabel(): string
    {
        return UploadPolicy::sizeLabel(
            (int) config('support.attachments.max_size_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB),
        );
    }
}

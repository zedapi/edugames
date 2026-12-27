<?php

namespace App\Filament\Pages;

use App\Exceptions\LiveBroadcastRefused;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Live\LiveBroadcastService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Attributes\Locked;
use SensitiveParameter;

class LiveBroadcast extends Page
{
    public const STUDIO_URL = 'https://studio.youtube.com';

    private const SHOW_LOCK_MS = 2000;

    private const CONFIRM_LOCK_MS = 800;

    private const STREAM_KEY_PATTERN = '/\A[A-Za-z0-9_-]{8,128}\z/';

    private const STATE_COLORS = [
        'off' => 'gray',
        'starting' => 'info',
        'retrying' => 'warning',
        'unknown' => 'warning',
        'on_air' => 'success',
        'hidden' => 'warning',
        'stopping' => 'warning',
        'ended' => 'gray',
        'failed' => 'danger',
    ];

    private const VIEWER_COLORS = [
        'game' => 'success',
        'card' => 'warning',
        'farewell' => 'warning',
        'unknown' => 'danger',
        'nothing' => 'gray',
    ];

    protected static ?string $slug = 'live-broadcast';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static ?int $navigationSort = 35;

    protected string $view = 'filament.pages.live-broadcast';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $channel = [];

    #[Locked]
    public ?string $pendingNotice = null;

    #[Locked]
    public ?string $streamKeyError = null;

    private bool $sessionLoaded = false;

    private ?LiveSession $session = null;

    public static function canAccess(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User
            && $actor->hasAdminPermission((string) config('admin.permissions.live_manage'));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess() && self::isAvailable();
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.live_broadcast');
    }

    public function getTitle(): string
    {
        return __('admin.navigation.live_broadcast');
    }

    public function getSubheading(): ?string
    {
        return __('admin.live_broadcast.subheading');
    }

    #[Unexposed]
    public function getHeader(): ViewContract
    {
        return view('filament.pages.live-broadcast.header', [
            'heading' => $this->getTitle(),
            'subheading' => $this->getSubheading(),
            'actions' => $this->getCachedHeaderActions(),
            'actionsKey' => implode('-', array_keys(array_filter(
                $this->getCachedHeaderActions(),
                fn (Action $action): bool => $action->isVisible(),
            ))),
            'facts' => $this->connectionFacts(),
            'status' => __('admin.live_broadcast.status_line', [
                'state' => __('admin.live_broadcast.states.'.$this->state()),
                'viewers' => __('admin.live_broadcast.viewers.'.$this->viewers()),
            ]),
        ]);
    }

    /**
     * @return array<string>
     */
    #[Unexposed]
    public function getPageClasses(): array
    {
        return ['admin-live-page'];
    }

    #[Unexposed]
    public function hasErrorNotifications(): bool
    {
        return false;
    }

    public function mount(): void
    {
        abort_unless(self::isAvailable(), 404);

        $channel = $this->broadcast()->channel();

        $this->form->fill([
            'label' => $channel?->label,
            'ingest_url' => $channel->ingest_url ?? config('live.ingest_urls.0'),
            'watch_url' => $channel?->watch_url,
        ]);
    }

    public function rendering(): void
    {
        if ($this->pendingNotice !== null && $this->activeSession()?->isConfirmed() !== false) {
            $this->closePendingNotice();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('channel')
            ->columns(['md' => 2])
            ->components([
                TextInput::make('label')
                    ->label(__('admin.live_broadcast.channel.label'))
                    ->prefixIcon('heroicon-o-tag')
                    ->required()
                    ->disabled(fn (): bool => $this->isChannelLocked())
                    ->dehydrated()
                    ->maxLength(120),
                Select::make('ingest_url')
                    ->label(__('admin.live_broadcast.channel.ingest_url'))
                    ->prefixIcon('heroicon-o-server')
                    ->options(fn (): array => array_combine(
                        (array) config('live.ingest_urls'),
                        (array) config('live.ingest_urls'),
                    ))
                    ->selectablePlaceholder(false)
                    ->required()
                    ->disabled(fn (): bool => $this->isChannelLocked())
                    ->dehydrated(),
                TextInput::make('watch_url')
                    ->label(__('admin.live_broadcast.channel.watch_url'))
                    ->helperText(__('admin.live_broadcast.channel.watch_url_help'))
                    ->prefixIcon('heroicon-o-link')
                    ->placeholder('https://www.youtube.com/...')
                    ->url()
                    ->startsWith(['https://'])
                    ->validationMessages([
                        'url' => __('admin.live_broadcast.channel.watch_url_invalid'),
                        'starts_with' => __('admin.live_broadcast.channel.watch_url_invalid'),
                    ])
                    ->disabled(fn (): bool => $this->isChannelLocked())
                    ->dehydrated()
                    ->maxLength(255)
                    ->columnSpanFull(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make(__('admin.live_broadcast.notices.disabled_title'))
                ->description(__('admin.live_broadcast.notices.disabled_body'))
                ->warning()
                ->visible(fn (): bool => ! LiveBroadcastService::enabled()),
            Callout::make(__('admin.live_broadcast.notices.no_key_title'))
                ->description($this->textWithLink(
                    __('admin.live_broadcast.notices.no_key_body'),
                    __('admin.live_broadcast.notices.no_key_link'),
                    '#live-stream-key',
                ))
                ->info()
                ->visible(fn (): bool => LiveBroadcastService::enabled()
                    && $this->activeSession() === null
                    && ! $this->hasStreamKey()),
            Callout::make(__('admin.live_broadcast.notices.supervisor_lost_title'))
                ->description($this->textWithStudio(__('admin.live_broadcast.notices.supervisor_lost_body')))
                ->danger()
                ->extraAttributes(['role' => 'alert'])
                ->visible(fn (): bool => $this->isSupervisorLost()),
            Callout::make(__('admin.live_broadcast.notices.silent_title'))
                ->description($this->textWithStudio(__('admin.live_broadcast.notices.silent_body')))
                ->danger()
                ->extraAttributes(['role' => 'alert'])
                ->visible(fn (): bool => $this->activeSession() !== null
                    && $this->activeSession()->silentForSeconds() >= LiveSession::SILENT_AFTER_SECONDS),
            Callout::make(__('admin.live_broadcast.notices.not_confirmed_title'))
                ->description(__('admin.live_broadcast.notices.not_confirmed_body'))
                ->warning()
                ->visible(fn (): bool => $this->activeSession()?->isConfirmed() === false),
            Grid::make(['lg' => 2])->extraAttributes([
                'class' => 'admin-live-watch',
                'x-data' => '{}',
                'x-bind:data-stale' => '$store.liveConnection?.problem ? \'yes\' : null',
            ])->schema([
                Section::make(new HtmlString('<span id="live-state-heading" class="admin-live-heading" tabindex="-1">'
                    .e(__('admin.live_broadcast.sections.state')).'</span>'))
                    ->icon(Heroicon::OutlinedSignal)
                    ->afterHeader(View::make('filament.pages.live-broadcast.stale'))
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('state')
                            ->label(__('admin.live_broadcast.fields.state'))
                            ->state(fn (): string => __('admin.live_broadcast.states.'.$this->state()))
                            ->helperText(fn (): string|HtmlString => $this->stateHelpText())
                            ->badge()
                            ->color(fn (): string => self::STATE_COLORS[$this->state()] ?? 'gray'),
                        TextEntry::make('viewers')
                            ->label(__('admin.live_broadcast.fields.viewers'))
                            ->state(fn (): string => __('admin.live_broadcast.viewers.'.$this->viewers()))
                            ->badge()
                            ->color(fn (): string => self::VIEWER_COLORS[$this->viewers()] ?? 'gray'),
                        TextEntry::make('time_left')
                            ->label(__('admin.live_broadcast.fields.time_left'))
                            ->icon(Heroicon::OutlinedClock)
                            ->state(fn (): ?string => $this->timeLeft())
                            ->placeholder('-'),
                        TextEntry::make('reason')
                            ->label(__('admin.live_broadcast.fields.reason'))
                            ->state(fn (): ?string => $this->reason())
                            ->icon(fn (): ?Heroicon => $this->isPictureLost() ? Heroicon::OutlinedExclamationTriangle : null)
                            ->color(fn (): ?string => $this->isPictureLost() ? 'warning' : null)
                            ->visible(fn (): bool => filled($this->session()?->reason)),
                        TextEntry::make('watch_url')
                            ->label(__('admin.live_broadcast.channel.watch_url'))
                            ->icon(Heroicon::OutlinedLink)
                            ->state(fn (): ?string => $this->broadcast()->channel()?->watch_url)
                            ->url(fn (?string $state): ?string => $state, shouldOpenInNewTab: true)
                            ->visible(fn (): bool => filled($this->broadcast()->channel()?->watch_url))
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.live_broadcast.sections.preview'))
                    ->icon(Heroicon::OutlinedPhoto)
                    ->description(__('admin.live_broadcast.preview.description'))
                    ->afterHeader(View::make('filament.pages.live-broadcast.stale'))
                    ->schema([
                        View::make('filament.pages.live-broadcast.preview')
                            ->viewData(fn (): array => $this->previewPicture()),
                    ]),
            ]),
            Section::make(__('admin.live_broadcast.sections.health'))
                ->icon(Heroicon::OutlinedHeart)
                ->columns(['default' => 2, 'md' => 3, 'xl' => 6])
                ->visible(fn (): bool => $this->activeSession() !== null)
                ->schema([
                    $this->healthEntry('fps', 'fps'),
                    $this->healthEntry('speed', 'speed', 'x'),
                    $this->healthEntry('dropped', 'dropped'),
                    $this->healthEntry('kbps', 'bitrate', ' kbps'),
                    TextEntry::make('restarts')
                        ->label(__('admin.live_broadcast.fields.restarts'))
                        ->state(fn (): ?int => $this->activeSession()?->restarts),
                    TextEntry::make('last_report')
                        ->label(__('admin.live_broadcast.fields.last_report'))
                        ->state(fn (): string => $this->lastReport())
                        ->color(fn (): ?string => $this->activeSession() !== null
                            && $this->activeSession()->silentForSeconds() > LiveSession::FRESH_REPORT_SECONDS ? 'danger' : null),
                ]),
        ]);
    }

    public function checklist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.live_broadcast.sections.checklist'))
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->description(__('admin.live_broadcast.checklist.description'))
                ->schema([
                    UnorderedList::make(array_map(
                        fn (string $step): Text => Text::make(__('admin.live_broadcast.checklist.'.$step)),
                        ['key', 'auto', 'audience', 'test'],
                    ))->columns(['default' => 1, 'sm' => 1, 'lg' => 1]),
                    Text::make($this->studioLink()),
                ]),
        ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('start')
                ->label(__('admin.live_broadcast.actions.start'))
                ->icon(Heroicon::OutlinedPlay)
                ->visible(fn (): bool => $this->activeSession() === null)
                ->disabled(fn (): bool => ! LiveBroadcastService::enabled() || ! $this->hasStreamKey())
                ->tooltip(fn (): ?string => match (true) {
                    ! LiveBroadcastService::enabled() => __('admin.live_broadcast.refusals.disabled'),
                    ! $this->hasStreamKey() => __('admin.live_broadcast.refusals.no_key'),
                    default => null,
                })
                ->requiresConfirmation()
                ->modalHeading(__('admin.live_broadcast.confirm.start_title'))
                ->modalDescription(fn (): string => __('admin.live_broadcast.confirm.start_body', [
                    'channel' => (string) $this->broadcast()->channel()?->label,
                ]))
                ->modalSubmitAction($this->lockedAtFirst(self::CONFIRM_LOCK_MS))
                ->modalSubmitActionLabel(__('admin.live_broadcast.actions.start'))
                ->modalCancelActionLabel(__('admin.live_broadcast.actions.back'))
                ->modalContentFooter(fn (): ViewContract => $this->connectionAlert())
                ->schema([
                    Select::make('locale')
                        ->label(__('admin.live_broadcast.fields.locale'))
                        ->options(fn (): array => array_map(
                            fn (array $locale): string => (string) $locale['native'],
                            (array) config('localization.enabled'),
                        ))
                        ->default('uz')
                        ->selectablePlaceholder(false)
                        ->required(),
                    Select::make('minutes')
                        ->label(__('admin.live_broadcast.fields.duration'))
                        ->options(fn (): array => collect((array) config('live.durations'))
                            ->mapWithKeys(fn (int $minutes): array => [$minutes => __('admin.live_broadcast.minutes', ['count' => $minutes])])
                            ->all())
                        ->default(fn (): int => (int) config('live.default_duration'))
                        ->selectablePlaceholder(false)
                        ->required(),
                ])
                ->action(fn (array $data) => $this->perform(
                    'start',
                    fn (User $actor): LiveSession => $this->broadcast()->start($actor, (string) $data['locale'], (int) $data['minutes']),
                )),
            Action::make('hide')
                ->label(__('admin.live_broadcast.actions.hide'))
                ->icon(Heroicon::OutlinedEyeSlash)
                ->color('danger')
                ->visible(fn (): bool => $this->activeSession()?->isOn() === true && ! $this->isHideConfirmed())
                ->action(fn () => $this->perform('hide', fn (User $actor): LiveSession => $this->broadcast()->hide($actor))),
            Action::make('resume')
                ->label(__('admin.live_broadcast.actions.resume'))
                ->icon(Heroicon::OutlinedEye)
                ->visible(fn (): bool => $this->activeSession()?->isOn() === true && $this->isHideConfirmed())
                ->disabled(fn (): bool => ! LiveBroadcastService::enabled())
                ->requiresConfirmation()
                ->modalHeading(__('admin.live_broadcast.confirm.resume_title'))
                ->modalDescription(__('admin.live_broadcast.confirm.resume_body'))
                ->modalSubmitAction($this->lockedAtFirst(self::SHOW_LOCK_MS))
                ->modalSubmitActionLabel(__('admin.live_broadcast.actions.resume'))
                ->modalCancelActionLabel(__('admin.live_broadcast.actions.back'))
                ->modalContentFooter(fn (): ViewContract => $this->connectionAlert())
                ->action(fn () => $this->perform('resume', fn (User $actor): LiveSession => $this->broadcast()->resume($actor))),
            Action::make('stop')
                ->label(__('admin.live_broadcast.actions.stop'))
                ->icon(Heroicon::OutlinedStop)
                ->color('gray')
                ->visible(fn (): bool => $this->activeSession()?->isOn() === true)
                ->requiresConfirmation()
                ->modalHeading(__('admin.live_broadcast.confirm.stop_title'))
                ->modalDescription(__('admin.live_broadcast.confirm.stop_body'))
                ->modalSubmitAction($this->lockedAtFirst(self::CONFIRM_LOCK_MS))
                ->modalSubmitActionLabel(__('admin.live_broadcast.actions.stop'))
                ->modalCancelActionLabel(__('admin.live_broadcast.actions.back'))
                ->modalContentFooter(fn (): ViewContract => $this->connectionAlert())
                ->action(fn () => $this->perform('stop', fn (User $actor): LiveSession => $this->broadcast()->stop($actor))),
        ];
    }

    public function saveChannel(#[SensitiveParameter] mixed $streamKey = null): void
    {
        $this->authorizeCall('save_channel');

        $streamKey = is_string($streamKey) ? trim($streamKey) : '';
        $this->streamKeyError = match (true) {
            $streamKey === '' && ! $this->hasStreamKey() => 'key_required',
            $streamKey !== '' && preg_match(self::STREAM_KEY_PATTERN, $streamKey) !== 1 => 'key_invalid',
            default => null,
        };
        $data = $this->form->getState();

        if ($this->streamKeyError !== null) {
            return;
        }

        $saved = $this->perform('save_channel', fn (User $actor): LiveChannel => $this->broadcast()->saveChannel($actor, [
            'label' => (string) $data['label'],
            'ingest_url' => (string) $data['ingest_url'],
            'watch_url' => filled($data['watch_url'] ?? null) ? (string) $data['watch_url'] : null,
        ], $streamKey !== '' ? $streamKey : null));

        if ($saved) {
            $this->dispatch('live-channel-saved');
        }
    }

    public function pollInterval(): string
    {
        return $this->activeSession() === null ? '10s' : '2s';
    }

    public function streamKeyStatus(): string
    {
        $ending = $this->broadcast()->channel()?->streamKeyEnding();

        return $ending === null
            ? __('admin.live_broadcast.channel.key_missing')
            : __('admin.live_broadcast.channel.key_saved', ['ending' => $ending]);
    }

    public function isChannelLocked(): bool
    {
        return $this->activeSession() !== null;
    }

    private static function isAvailable(): bool
    {
        return LiveBroadcastService::enabled() || app(LiveBroadcastService::class)->active() !== null;
    }

    private function broadcast(): LiveBroadcastService
    {
        return app(LiveBroadcastService::class);
    }

    /**
     * @param  Closure(User): (LiveSession|LiveChannel)  $change
     */
    private function perform(string $action, Closure $change): bool
    {
        $actor = $this->authorizeCall($action);

        try {
            $result = $change($actor);
        } catch (LiveBroadcastRefused $refusal) {
            Notification::make()
                ->danger()
                ->title(__('admin.live_broadcast.refusals.'.$refusal->reason))
                ->send();

            return false;
        } finally {
            $this->sessionLoaded = false;
        }

        $this->dispatch('live-command-done', command: $action);

        $confirmed = $action === 'start' || ! $result instanceof LiveSession || $result->isConfirmed();

        $this->closePendingNotice();

        $notice = Notification::make()
            ->status($confirmed ? 'success' : 'warning')
            ->title(__(($confirmed || $action === 'stop' ? 'admin.live_broadcast.done.' : 'admin.live_broadcast.pending.').$action))
            ->send();

        $this->pendingNotice = $confirmed ? null : $notice->getId();

        return true;
    }

    private function closePendingNotice(): void
    {
        if ($this->pendingNotice !== null) {
            $this->dispatch('close-notification', id: $this->pendingNotice);
            $this->pendingNotice = null;
        }
    }

    private function authorizeCall(string $action): User
    {
        $actor = auth()->user();

        abort_unless(
            $actor instanceof User && $actor->hasAdminPermission((string) config('admin.permissions.live_manage')),
            403,
        );

        $impersonation = app(AdminImpersonationService::class);

        if (request()->hasSession() && $impersonation->isActive(request())) {
            app(AdminAuditLogService::class)->record(
                $impersonation->impersonator(request()),
                $actor,
                'user.impersonation_critical_action_blocked',
                __('admin.audit.summaries.impersonation_critical_action_blocked'),
                context: ['action' => 'live.'.$action],
            );

            abort(403);
        }

        return $actor;
    }

    private function session(): ?LiveSession
    {
        if (! $this->sessionLoaded) {
            $this->session = $this->broadcast()->current();
            $this->sessionLoaded = true;
        }

        return $this->session;
    }

    private function activeSession(): ?LiveSession
    {
        return $this->session()?->isActive() ? $this->session() : null;
    }

    private function hasStreamKey(): bool
    {
        return $this->broadcast()->channel()?->hasStreamKey() ?? false;
    }

    private function state(): string
    {
        $session = $this->session();
        $state = $session?->state() ?? 'off';

        return $state === 'starting' && (filled($session?->reason) || $session?->first_frame_at !== null) ? 'retrying' : $state;
    }

    private function stateHelp(): string
    {
        $state = $this->state();

        return match (true) {
            $this->isSupervisorLost() => LiveSession::REASON_SUPERVISOR_LOST,
            $state === 'hidden' && $this->session()?->isConfirmed() === false => 'hidden_pending',
            $state === 'retrying' && blank($this->session()?->reason) => 'reconnecting',
            default => $state,
        };
    }

    private function stateHelpText(): string|HtmlString
    {
        $help = __('admin.live_broadcast.state_help.'.$this->stateHelp(), [
            'count' => (int) $this->session()?->silentForSeconds(),
        ]);

        return $this->state() === 'unknown' ? $this->textWithStudio($help) : $help;
    }

    private function viewers(): string
    {
        $session = $this->session();
        $seen = $session?->viewersSee() ?? 'nothing';

        return $seen === 'game' && $this->isFarewellOn() ? 'farewell' : $seen;
    }

    private function isFarewellOn(): bool
    {
        $session = $this->activeSession();

        return $session !== null
            && ($session->phase === LiveSession::PHASE_STOPPING || (! $session->isOn() && $session->isConfirmed()));
    }

    private function isHideConfirmed(): bool
    {
        return $this->activeSession()?->isHidden() === true && $this->activeSession()->isConfirmed();
    }

    private function isSupervisorLost(): bool
    {
        return $this->session()?->isActive() === false
            && $this->session()->reason === LiveSession::REASON_SUPERVISOR_LOST;
    }

    /**
     * @return array{on: bool, hidden: bool, confirmed: bool, channel: string, every: int}
     */
    private function connectionFacts(): array
    {
        $session = $this->activeSession();

        return [
            'on' => $session?->isOn() === true,
            'hidden' => $session?->isHidden() === true,
            'confirmed' => $session?->isConfirmed() === true,
            'channel' => (string) $this->broadcast()->channel()?->updated_at?->getTimestamp(),
            'every' => (int) $this->pollInterval() * 1000,
        ];
    }

    private function lockedAtFirst(int $milliseconds): Closure
    {
        return fn (Action $action): Action => $action->extraAttributes([
            'data-live-lock' => $milliseconds,
            'x-bind:disabled' => '$store.liveConfirm?.locked',
        ]);
    }

    private function connectionAlert(): ViewContract
    {
        return view('filament.pages.live-broadcast.connection');
    }

    /**
     * @return array{shows: string, url: string|null}
     */
    private function previewPicture(): array
    {
        $shows = match (true) {
            $this->activeSession() === null => 'empty',
            $this->viewers() === LiveSession::SHOWN_CARD => 'card',
            default => 'picture',
        };

        return [
            'shows' => $shows,
            'url' => $shows === 'empty' ? null : route(
                'filament.'.config('admin.panel.id').'.live-broadcast.preview',
                $shows === 'card' ? ['shown' => 'card'] : ['t' => now()->getTimestampMs()],
            ),
        ];
    }

    private function studioLink(): HtmlString
    {
        return $this->link(__('admin.live_broadcast.studio.open'), self::STUDIO_URL, ['target' => '_blank', 'rel' => 'noopener noreferrer']);
    }

    private function textWithStudio(string $text): HtmlString
    {
        return new HtmlString(e($text).' '.$this->studioLink());
    }

    private function textWithLink(string $text, string $label, string $url): HtmlString
    {
        return new HtmlString(e($text).' '.$this->link($label, $url));
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private function link(string $label, string $url, array $attributes = []): HtmlString
    {
        $attributes = new ComponentAttributeBag(['class' => 'admin-live-link', 'href' => $url] + $attributes);

        return new HtmlString('<a '.$attributes->toHtml().'>'.e($label).'</a>');
    }

    private function timeLeft(): ?string
    {
        $session = $this->activeSession();

        return $session === null
            ? null
            : gmdate('H:i:s', max(0, (int) now()->diffInSeconds($session->ends_at, false)));
    }

    private function isPictureLost(): bool
    {
        return $this->session()?->reason === LiveSession::REASON_PICTURE_LOST;
    }

    private function reason(): ?string
    {
        $reason = (string) $this->session()?->reason;
        $key = 'admin.live_broadcast.reasons.'.$reason;

        return $reason !== '' && Lang::has($key) ? __($key) : $reason;
    }

    private function lastReport(): string
    {
        $session = $this->activeSession();

        return $session?->last_report_at === null
            ? __('admin.live_broadcast.no_report')
            : __('admin.live_broadcast.seconds_ago', ['count' => $session->silentForSeconds()]);
    }

    private function healthEntry(string $key, string $label, string $suffix = ''): TextEntry
    {
        return TextEntry::make($key)
            ->label(__('admin.live_broadcast.fields.'.$label))
            ->state(function () use ($key, $suffix): ?string {
                $value = $this->activeSession()?->encoder[$key] ?? null;

                return $value === null ? null : $value.$suffix;
            })
            ->placeholder('-');
    }
}

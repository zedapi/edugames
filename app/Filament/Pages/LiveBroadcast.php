<?php

namespace App\Filament\Pages;

use App\Exceptions\LiveBroadcastRefused;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Live\LiveBroadcastService;
use App\Services\Live\LiveGameClient;
use App\Services\Live\LiveMatch;
use App\Services\Live\LiveShow;
use App\Services\Live\LiveShowMoment;
use App\Services\Live\LiveSupervisorClient;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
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
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Attributes\Locked;
use SensitiveParameter;

class LiveBroadcast extends Page
{
    public const STUDIO_URL = 'https://studio.youtube.com';

    private const SHOW_LOCK_MS = 2000;

    private const CONFIRM_LOCK_MS = 800;

    private const SEARCH_NOTICES = ['pin_invalid', 'pin_unknown', 'too_many_searches', 'game_unreachable'];

    private const SEARCHES_A_MINUTE = 10;

    private const CAPTION_LENGTH = 60;

    private const SOUND_LATE_SECONDS = 10;

    private const SOUND_PAUSE_MS = 600;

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
        'waiting' => 'info',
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

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $match = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $asked = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Locked]
    public ?array $rooms = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $chosen = null;

    #[Locked]
    public ?string $matchNotice = null;

    #[Locked]
    public bool $gameSilent = false;

    #[Locked]
    public ?string $questionsShown = null;

    #[Locked]
    public ?string $captionError = null;

    #[Locked]
    public ?string $storedCaption = null;

    public ?string $caption = null;

    #[Locked]
    public ?int $soundReadyFor = null;

    #[Locked]
    public ?int $soundUnheardSince = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    private ?array $questions = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $matchView = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $soundView = null;

    /**
     * @var array<string, mixed>
     */
    private array $replacedChoice = [];

    private bool $isGameAsked = false;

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
                'viewers' => $this->words('viewers.'.$this->viewers()),
            ]),
            'commandNames' => $this->commandNames(),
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
        $this->followCaption();
    }

    public function hydrate(): void
    {
        if ($this->mountedActions !== []) {
            $this->forceRender();
        }
    }

    public function rendering(): void
    {
        if ($this->pendingNotice !== null && $this->activeSession()?->isConfirmed() !== false) {
            $this->closePendingNotice();
        }

        $this->lookAtTheGame();
        $this->chosen = $this->isChosenRoom() ? $this->match : $this->chosen;
        $this->followCaption();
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
                ->visible(fn (): bool => ! $this->isRoomBroadcast() && $this->isOrderUnconfirmed()),
            View::make('filament.pages.live-broadcast.match')
                ->visible(fn (): bool => $this->isRoomBroadcast())
                ->viewData(fn (): array => $this->matchView ??= $this->matchView()),
            View::make('filament.pages.live-broadcast.show')
                ->visible(fn (): bool => $this->isRunning() && $this->activeSession()?->isShow() === true)
                ->viewData(fn (): array => $this->showView()),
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
                            ->state(fn (): string => $this->words('viewers.'.$this->viewers()))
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
                        View::make('filament.pages.live-broadcast.sound')
                            ->visible(fn (): bool => $this->isSoundBroadcast())
                            ->viewData(fn (): array => $this->soundView ??= $this->soundView())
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
                ->modalDescription(fn (Action $action): string => __('admin.live_broadcast.confirm.'.(($action->getRawData()['source'] ?? null) === LiveSession::SOURCE_SHOW ? 'start_show' : 'start_body'), [
                    'channel' => (string) $this->broadcast()->channel()?->label,
                ]))
                ->modalSubmitAction($this->lockedAtFirst(self::CONFIRM_LOCK_MS))
                ->modalSubmitActionLabel(__('admin.live_broadcast.actions.start'))
                ->modalCancelActionLabel(__('admin.live_broadcast.actions.back'))
                ->modalContentFooter(fn (): ViewContract => $this->connectionAlert())
                ->stickyModalFooter()
                ->schema([
                    Radio::make('source')
                        ->label(__('admin.live_broadcast.fields.source'))
                        ->options(fn (): array => $this->sourceTexts('sources'))
                        ->descriptions(fn (): array => [
                            ...$this->sourceTexts('source_help'),
                            ...(LiveShow::locales() === [] ? [LiveSession::SOURCE_SHOW => __('admin.live_broadcast.refusals.show_locked')] : []),
                        ])
                        ->disableOptionWhen(fn (string $value): bool => $value === LiveSession::SOURCE_SHOW && LiveShow::locales() === [])
                        ->default(LiveSession::SOURCE_ROOM)
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            $locales = array_keys($this->localeOptions($get('source')));

                            if (! in_array($get('locale'), $locales, true)) {
                                $this->replacedChoice['locale'] = $get('locale');
                                $set('locale', $locales[0] ?? null);
                            }

                            if (! in_array((int) $get('minutes'), $this->durations($get('source')), true)) {
                                $this->replacedChoice['minutes'] = $get('minutes');
                                $set('minutes', (int) config('live.default_duration'));
                            }
                        })
                        ->required(),
                    Select::make('locale')
                        ->label(__('admin.live_broadcast.fields.locale'))
                        ->options(fn (Get $get): array => $this->localeOptions($get('source')))
                        ->dynamicOptions(false)
                        ->hint(fn (Get $get): ?string => $get('source') === LiveSession::SOURCE_SHOW ? __('admin.live_broadcast.show.locale_help') : null)
                        ->default('uz')
                        ->selectablePlaceholder(false)
                        ->required(),
                    Select::make('minutes')
                        ->label(__('admin.live_broadcast.fields.duration'))
                        ->options(fn (Get $get): array => collect($this->durations($get('source')))
                            ->mapWithKeys(fn (int $minutes): array => [$minutes => $this->durationLabel($minutes, $get('source'))])
                            ->all())
                        ->dynamicOptions(false)
                        ->default(fn (): int => (int) config('live.default_duration'))
                        ->selectablePlaceholder(false)
                        ->required(),
                ])
                ->action(function (Action $action, array $data): void {
                    $chosen = [...$data, ...$this->replacedChoice];
                    $isStarted = $this->perform('start', fn (User $actor): LiveSession => $this->broadcast()->start(
                        $actor,
                        (string) $chosen['locale'],
                        (int) $chosen['minutes'],
                        (string) ($chosen['source'] ?? ''),
                    ));

                    if (! $isStarted && $this->replacedChoice !== []) {
                        $action->halt();
                    }
                }),
            Action::make('hide')
                ->label(fn (): string => $this->words('actions.hide'))
                ->icon(Heroicon::OutlinedEyeSlash)
                ->color('danger')
                ->visible(fn (): bool => $this->activeSession()?->isOn() === true && ! $this->isHideConfirmed())
                ->action(fn () => $this->perform('hide', fn (User $actor): LiveSession => $this->broadcast()->hide($actor))),
            Action::make('resume')
                ->label(fn (): string => $this->words('actions.resume'))
                ->icon(Heroicon::OutlinedEye)
                ->visible(fn (): bool => $this->activeSession()?->isOn() === true && $this->isHideConfirmed())
                ->disabled(fn (): bool => ! LiveBroadcastService::enabled())
                ->requiresConfirmation()
                ->modalHeading(fn (): string => $this->words('confirm.resume_title'))
                ->modalDescription(fn (): string => $this->resumeText())
                ->modalSubmitAction($this->lockedAtFirst(self::SHOW_LOCK_MS))
                ->modalSubmitActionLabel(fn (): string => $this->words('actions.resume'))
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
                ->modalDescription(fn (): string => __('admin.live_broadcast.confirm.'.($this->isUncountedShow() ? 'stop_show' : 'stop_body')))
                ->modalSubmitAction($this->lockedAtFirst(self::CONFIRM_LOCK_MS))
                ->modalSubmitActionLabel(__('admin.live_broadcast.actions.stop'))
                ->modalCancelActionLabel(__('admin.live_broadcast.actions.back'))
                ->modalContentFooter(fn (): ViewContract => $this->connectionAlert())
                ->action(fn () => $this->perform('stop', fn (User $actor): LiveSession => $this->broadcast()->stop($actor))),
        ];
    }

    protected function putOnAirAction(): Action
    {
        return Action::make('putOnAir')
            ->label(fn (): string => __('admin.live_broadcast.actions.'.($this->isChosenRoom() ? 'put_on_air_again' : 'put_on_air')))
            ->icon(Heroicon::OutlinedSignal)
            ->size(Size::Large)
            ->color(fn (): string => $this->isChosen() ? 'gray' : 'primary')
            ->disabled(fn (): bool => $this->mountedActions === [] && $this->putOnAirObstacle() !== null)
            ->requiresConfirmation()
            ->mountUsing(function (): void {
                $this->asked = $this->match;
            })
            ->modalIcon(Heroicon::OutlinedSignal)
            ->modalHeading(__('admin.live_broadcast.confirm.put_on_air_title'))
            ->modalDescription(__('admin.live_broadcast.confirm.put_on_air_body'))
            ->modalContent(fn (): ViewContract => view('filament.pages.live-broadcast.people', [
                'match' => $this->asked,
                'isAsked' => true,
                'isHidden' => $this->activeSession()?->isHidden() === true,
                'replaces' => $this->replacedByAsked(),
                'storedCaption' => $this->activeSession()?->caption,
                'isCaptionUnsaved' => $this->cleanCaption() !== (string) $this->activeSession()?->caption,
            ]))
            ->modalSubmitAction($this->lockedAtFirst(self::SHOW_LOCK_MS))
            ->modalSubmitActionLabel(__('admin.live_broadcast.actions.put_on_air'))
            ->modalCancelActionLabel(__('admin.live_broadcast.actions.back'))
            ->modalContentFooter(fn (): ViewContract => $this->connectionAlert())
            ->action(fn () => $this->putAskedOnAir());
    }

    protected function takeOffAirAction(): Action
    {
        return Action::make('takeOffAir')
            ->label(__('admin.live_broadcast.actions.take_off_air'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('gray')
            ->extraAttributes(['aria-describedby' => 'live-take-off-help'])
            ->action(fn () => $this->perform('take_off_air', fn (User $actor): LiveSession => $this->broadcast()->takeOffAir($actor)));
    }

    public function chooseRoom(#[SensitiveParameter] mixed $room = null): void
    {
        $actor = $this->authorizeCall('choose_room');

        $own = array_column($this->rooms ?? [], 'room');
        $offered = [...$own, $this->activeSession()?->room_mark];

        if (! $this->isRoomBroadcast() || ! LiveMatch::isMark($room) || ! in_array($room, $offered, true)) {
            return;
        }

        $this->showFound($this->lookUp($actor, in_array($room, $own, true) ? 'own_room' : 'chosen_match', $room), 'room_closed');

        if ($this->matchNotice === 'room_closed') {
            $this->focusFirstOf('live-match-notice');
        }
    }

    public function findMatch(#[SensitiveParameter] mixed $code = null): void
    {
        $actor = $this->authorizeCall('find_match');

        if (! $this->isRoomBroadcast()) {
            return;
        }

        $code = is_string($code) ? trim($code) : '';

        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            $this->matchNotice = 'pin_invalid';

            return;
        }

        $key = 'live-match-search:'.$actor->getKey();

        if (RateLimiter::tooManyAttempts($key, self::SEARCHES_A_MINUTE)) {
            $this->matchNotice = 'too_many_searches';

            return;
        }

        RateLimiter::hit($key);
        $this->showFound($this->lookUp($actor, 'pin', $code), 'pin_unknown');
    }

    public function saveCaption(): void
    {
        $this->authorizeCall('save_caption');

        $caption = $this->cleanCaption();
        $this->captionError = strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')) / 2 > self::CAPTION_LENGTH ? 'caption_long' : null;

        if ($this->captionError !== null) {
            $this->focusFirstOf('live-caption');

            return;
        }

        $this->caption = $caption;
        $this->perform('save_caption', fn (User $actor): LiveSession => $this->broadcast()->saveCaption($actor, $caption === '' ? null : $caption));
    }

    public function setSound(mixed $part = null, mixed $isOn = null): void
    {
        $this->authorizeCall('set_sound');

        if (! $this->isSoundBroadcast() || ! in_array($part, LiveSession::SOUND_PARTS, true) || ! is_bool($isOn)) {
            return;
        }

        $isSaved = $this->perform('set_sound', fn (User $actor): LiveSession => $this->broadcast()->setSound($actor, $part, $isOn));
        $this->soundUnheardSince = null;
        $this->soundReadyFor = $isSaved ? $this->soundReadyFor : null;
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

    private function game(): LiveGameClient
    {
        $this->isGameAsked = true;

        return app(LiveGameClient::class);
    }

    private function isRunning(): bool
    {
        return LiveBroadcastService::enabled() && $this->activeSession()?->isOn() === true;
    }

    private function isRoomBroadcast(): bool
    {
        return $this->isRunning() && $this->activeSession()?->isRoom() === true;
    }

    private function isSoundBroadcast(): bool
    {
        return $this->isRunning() && $this->activeSession()?->hasSoundSwitches() === true;
    }

    private function isUncountedShow(): bool
    {
        $session = $this->activeSession();

        return $session?->isShow() === true && $session->show_counted_at === null;
    }

    private function isOrderUnconfirmed(): bool
    {
        $session = $this->activeSession();

        if ($session === null || $session->isConfirmed()) {
            return false;
        }

        if (! $session->isRoom() || ! $session->isAcknowledged() || $session->isHidden()) {
            return true;
        }

        return ! $session->hasMatch() && $session->phase === LiveSession::PHASE_LIVE;
    }

    private function lookAtTheGame(): void
    {
        $actor = auth()->user();

        if (! $this->isRoomBroadcast() || ! $actor instanceof User) {
            $this->reset('match', 'asked', 'rooms', 'chosen', 'matchNotice', 'gameSilent', 'questionsShown', 'caption', 'storedCaption', 'captionError');

            return;
        }

        if ($this->isGameAsked) {
            return;
        }

        $chosen = $this->activeSession()?->room_mark;
        $viewed = $this->match['room'] ?? ($this->matchNotice === null ? $chosen : null);
        $found = $this->game()->look((int) $actor->getKey(), array_values(array_unique(array_filter([$viewed, $chosen]))));

        if ($found === null) {
            $this->gameSilent = $this->gameSilent || $this->rooms === null;

            return;
        }

        $this->rooms = $found['rooms'] === null
            ? $this->rooms
            : array_map(fn (LiveMatch $match): array => $match->listing(), $found['rooms']);

        if ($viewed !== null) {
            $this->show($found['matches'][$viewed], $viewed);
        }

        if ($chosen !== null && $found['matches'][$chosen] instanceof LiveMatch) {
            $this->chosen = $found['matches'][$chosen]->summary();
        }

        $this->gameSilent = $found['rooms'] === null || in_array(null, $found['matches'], true);
    }

    private function followCaption(): void
    {
        $stored = $this->activeSession()?->caption;

        if ($stored === $this->storedCaption) {
            return;
        }

        if ($this->cleanCaption() === (string) $this->storedCaption) {
            $this->caption = $stored;
        }

        $this->storedCaption = $stored;
    }

    private function cleanCaption(): string
    {
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) $this->caption));
    }

    private function lookUp(User $actor, string $by, #[SensitiveParameter] string $value): LiveMatch|false|null
    {
        $this->isGameAsked = true;

        return $this->broadcast()->lookUp($actor, $by, $value);
    }

    private function showFound(LiveMatch|false|null $match, string $missing): void
    {
        $this->matchNotice = match (true) {
            $match === null => 'game_unreachable',
            $match === false => $missing,
            default => null,
        };

        if ($match instanceof LiveMatch) {
            $this->show($match, $match->room());
            $this->focusFirstOf('live-found-heading');
        }
    }

    private function focusFirstOf(string ...$ids): void
    {
        $this->dispatch('live-focus', ids: $ids);
    }

    private function show(LiveMatch|false|null $match, ?string $room): void
    {
        if ($match === null) {
            return;
        }

        $this->gameSilent = false;

        if ($match === false) {
            $this->match = null;
            $this->questionsShown = null;
            $this->matchNotice ??= $room === $this->activeSession()?->room_mark ? null : 'room_gone';

            return;
        }

        $this->match = $match->summary();
        $this->questions = $match->questions();
    }

    private function putAskedOnAir(): void
    {
        $asked = $this->asked;
        $this->matchNotice = null;

        $this->isGameAsked = true;
        $isDone = $this->perform('put_on_air', fn (User $actor): LiveSession => $this->broadcast()->putOnAir(
            $actor,
            (string) ($asked['room'] ?? ''),
            $asked['people'] ?? null,
            fn (LiveMatch|false|null $match) => $this->show($match, $asked['room'] ?? null),
        ));

        if (! $isDone) {
            $this->focusFirstOf('live-match-notice', 'live-found-heading', 'live-match-state');
        }

        if ($this->match !== null && ($this->match['people'] ?? null) !== ($asked['people'] ?? null)) {
            $this->matchNotice = 'people_changed';
        } elseif ($isDone && $this->activeSession()?->room_mark !== $asked['room']) {
            $this->matchNotice = 'replaced';
        }
    }

    private function isChosen(): bool
    {
        $session = $this->activeSession();

        return $this->match !== null
            && $session?->room_mark === $this->match['room']
            && $session->room_people === $this->match['people'];
    }

    private function isChosenRoom(): bool
    {
        return $this->match !== null && $this->activeSession()?->room_mark === $this->match['room'];
    }

    private function isOnItsWay(): bool
    {
        return in_array($this->activeSession()?->room_state, [null, 'empty', 'opening', 'on_air'], true);
    }

    private function chosenNames(): ?string
    {
        $session = $this->activeSession();

        foreach ([$this->match, $this->chosen] as $match) {
            if ($match !== null && $match['room'] === $session?->room_mark) {
                $isSame = $match['people'] === $session->room_people || $session->room_state === 'people_changed';

                return $isSame ? $this->namesOf($match['host']['name'], $match['guest']['name'] ?? null) : null;
            }
        }

        return null;
    }

    private function namesOf(string $host, ?string $guest): string
    {
        return $guest === null
            ? $host.', '.__('admin.live_broadcast.match.no_guest_yet')
            : $host.' '.__('admin.live_broadcast.match.versus').' '.$guest;
    }

    private function replacedByAsked(): ?string
    {
        $session = $this->activeSession();

        if ($session?->hasMatch() !== true || $session->room_mark === ($this->asked['room'] ?? null)) {
            return null;
        }

        $names = $this->chosenNames();

        return $names === null
            ? __('admin.live_broadcast.confirm.put_on_air_replaces')
            : __('admin.live_broadcast.confirm.put_on_air_replaces_named', ['names' => $names]);
    }

    private function resumeText(): string
    {
        if (! $this->isRoomBroadcast()) {
            return __('admin.live_broadcast.confirm.'.($this->activeSession()?->isShow() === true ? 'resume_show' : 'resume_body'));
        }

        if ($this->activeSession()?->hasMatch() !== true || ! $this->isOnItsWay()) {
            return __('admin.live_broadcast.confirm.resume_waiting');
        }

        $names = $this->chosenNames();

        return $names === null
            ? __('admin.live_broadcast.confirm.resume_unnamed')
            : __('admin.live_broadcast.confirm.resume_match', ['names' => $names]);
    }

    private function putOnAirObstacle(): ?string
    {
        return match (true) {
            $this->match === null => 'nothing',
            $this->match['guest'] === null || $this->match['people'] === null => 'no_guest',
            $this->match['too_long'] !== [] => 'too_long',
            default => null,
        };
    }

    private function roomSituation(): string
    {
        $session = $this->activeSession();

        return match (true) {
            $session === null || ! $session->hasMatch() => 'empty',
            $session->state() === 'unknown' => 'unknown',
            $session->isHidden() && $this->isOnItsWay() => 'hidden',
            $session->room_state === null || $session->room_state === 'empty' => 'opening',
            $session->room_state === 'on_air' && $session->viewersSee() !== LiveSession::SHOWN_GAME => 'not_reaching',
            in_array($session->room_state, LiveSession::ROOM_STATES, true) => $session->room_state,
            default => 'unknown',
        };
    }

    private function situationHelp(string $situation, bool $isElsewhere): string
    {
        return __('admin.live_broadcast.match.situations.'.$situation.'.'.match (true) {
            $situation === 'not_reaching' && blank($this->activeSession()?->reason) => 'help_wait',
            $isElsewhere && in_array($situation, ['people_changed', 'page_lost'], true) => 'help_elsewhere',
            default => 'help',
        });
    }

    private function shownInstead(string $situation): ?string
    {
        $shown = $this->activeSession()?->viewersSee();

        if ($situation === 'not_reaching') {
            return $shown;
        }

        $expected = $this->activeSession()?->isHidden() === true ? LiveSession::SHOWN_CARD : LiveSession::SHOWN_WAITING;

        return $shown === $expected ? $shown : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function matchView(): array
    {
        $situation = $this->roomSituation();
        $hasMatch = $this->activeSession()?->hasMatch() === true;
        $isElsewhere = $hasMatch && ! $this->isChosenRoom();
        $isMatchFirst = $hasMatch && $this->match !== null;
        $version = $this->questions === null || $this->match === null
            ? $this->questionsShown
            : $this->match['room'].'-'.substr(hash('sha256', serialize([$isMatchFirst, $this->questions])), 0, 12);
        $isNew = $version !== null && $version !== $this->questionsShown;
        $this->questionsShown = $version;

        return [
            'situation' => $situation,
            'tone' => ['on_air' => 'good', 'empty' => 'calm', 'opening' => 'calm', 'finished' => 'calm', 'hidden' => 'calm'][$situation] ?? 'warning',
            'help' => $this->situationHelp($situation, $isElsewhere),
            'sees' => in_array($situation, ['on_air', 'opening', 'unknown'], true) ? null : $this->shownInstead($situation),
            'names' => $hasMatch ? $this->chosenNames() : null,
            'isUnconfirmed' => $this->isOrderUnconfirmed(),
            'hasMatch' => $hasMatch,
            'isMatchFirst' => $isMatchFirst,
            'chosenRoom' => $this->activeSession()?->room_mark,
            'isChosen' => $this->isChosen(),
            'isElsewhere' => $isElsewhere,
            'isHidden' => $this->activeSession()?->isHidden() === true,
            'match' => $this->match,
            'rooms' => $this->rooms === null ? null : array_map(
                fn (array $room): array => [...$room, 'names' => $this->namesOf($room['host'], $room['guest'])],
                $this->rooms,
            ),
            'silent' => $this->gameSilent,
            'notice' => $this->matchNotice,
            'isSearchNotice' => in_array($this->matchNotice, self::SEARCH_NOTICES, true),
            'isOffered' => ! $this->isChosen() || ! $this->isOnItsWay(),
            'obstacle' => $this->putOnAirObstacle(),
            'questionsVersion' => $version,
            'questions' => $isNew ? $this->questions : null,
            'putOnAir' => $this->getAction('putOnAir'),
            'takeOffAir' => $this->getAction('takeOffAir'),
            'captionLength' => self::CAPTION_LENGTH,
            'captionError' => $this->captionError,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function soundView(): array
    {
        $session = $this->activeSession();
        $refusal = null;

        if ($session !== null && $this->soundReadyFor !== $session->id) {
            $refusal = app(LiveSupervisorClient::class)->soundRefusal();
            $this->soundUnheardSince = null;
        }

        if ($refusal === null) {
            $this->soundReadyFor = $session?->id;
        }

        $now = (int) now()->getTimestamp();
        $status = match (true) {
            $refusal !== null => null,
            $session?->isSoundOnAir() === true => 'on_air',
            $session?->isSilent() === true => 'quiet',
            default => 'saved',
        };
        $this->soundUnheardSince = $status === 'saved' ? ($this->soundUnheardSince ?? $now) : null;

        return [
            'switches' => ['music' => $session?->music_on === true, 'effects' => $session?->effects_on === true],
            'refusal' => $refusal,
            'status' => $status === 'saved' && $now - $this->soundUnheardSince >= self::SOUND_LATE_SECONDS ? 'late' : $status,
            'pause' => self::SOUND_PAUSE_MS,
            'help' => match (true) {
                $session?->isShow() !== true => 'help',
                $refusal === null => 'help_show',
                default => null,
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function showView(): array
    {
        $session = $this->activeSession();
        $moment = $session === null || $session->state() === 'unknown' ? null : LiveShowMoment::of($session);
        $situation = $moment->situation ?? 'unknown';
        $match = $moment?->match;
        $sees = $session?->viewersSee();
        $isHidden = $session?->isHidden() === true;
        $isSeen = $sees === LiveSession::SHOWN_GAME || in_array($situation, ['preparing', 'unknown'], true);

        return [
            'title' => __('admin.live_broadcast.show.situations.'.$situation.'.title', [
                'stage' => $match === null ? '' : __('admin.live_broadcast.show.stages.'.$match['stage']),
                'number' => $match['number'] ?? 0,
                'of' => $match['of'] ?? 0,
            ]),
            'names' => $match === null ? null : __('admin.live_broadcast.show.characters.'.$match['left'])
                .' '.__('admin.live_broadcast.match.versus').' '.__('admin.live_broadcast.show.characters.'.$match['right']),
            'sees' => $isSeen ? null : __('admin.live_broadcast.match.sees.'.$sees),
            'help' => match (true) {
                $situation === 'unknown' => __('admin.live_broadcast.match.situations.unknown.help'),
                $isSeen => __('admin.live_broadcast.show.situations.'.$situation.'.help'),
                $isHidden => __('admin.live_broadcast.show.goes_on'),
                default => $this->situationHelp('not_reaching', false),
            },
            'tone' => match (true) {
                $situation === 'unknown', ! $isSeen && ! $isHidden => 'warning',
                $situation === 'preparing', $isHidden => 'calm',
                default => 'good',
            },
            'isCounted' => $session?->show_counted_at !== null,
            'leftLabel' => $moment?->secondsLeft === null ? null : __('admin.live_broadcast.show.left.'.$situation),
            'left' => $moment?->secondsLeft === null ? null : sprintf('%d:%02d', intdiv($moment->secondsLeft, 60), $moment->secondsLeft % 60),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function localeOptions(mixed $source): array
    {
        $names = array_map(fn (array $locale): string => (string) $locale['native'], (array) config('localization.enabled'));

        return $source === LiveSession::SOURCE_SHOW ? array_intersect_key($names, array_flip(LiveShow::locales())) : $names;
    }

    private function durationLabel(int $minutes, mixed $source): string
    {
        $length = $source === LiveSession::SOURCE_SHOW ? LiveShow::LENGTHS[$minutes] ?? null : null;

        return $length === null
            ? __('admin.live_broadcast.minutes', ['count' => $minutes])
            : __('admin.live_broadcast.show.minutes', ['count' => $minutes, 'length' => $length]);
    }

    /**
     * @return list<int>
     */
    private function durations(mixed $source): array
    {
        return (array) config('live.durations.'.(in_array($source, LiveSession::SOURCES, true) ? $source : LiveSession::SOURCE_ROOM));
    }

    /**
     * @return array<string, string>
     */
    private function sourceTexts(string $group): array
    {
        return array_combine(LiveSession::SOURCES, array_map(
            fn (string $source): string => __('admin.live_broadcast.'.$group.'.'.$source),
            LiveSession::SOURCES,
        ));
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

        if ($action === 'set_sound') {
            return true;
        }

        $this->closePendingNotice();

        if ($action !== 'save_caption' && $result instanceof LiveSession && $result->isOvertaken()) {
            Notification::make()->warning()->title(__('admin.live_broadcast.overtaken'))->send();

            return true;
        }

        $confirmed = in_array($action, ['start', 'save_caption'], true) || ! $result instanceof LiveSession || $result->isConfirmed();

        $notice = Notification::make()
            ->status(match (true) {
                $confirmed => 'success',
                in_array($action, ['put_on_air', 'take_off_air'], true) => 'info',
                default => 'warning',
            })
            ->title($this->words(($confirmed || $action === 'stop' ? 'done.' : 'pending.').$this->noticeKey($action, $result)))
            ->send();

        $this->pendingNotice = $confirmed ? null : $notice->getId();

        return true;
    }

    private function noticeKey(string $action, LiveSession|LiveChannel $result): string
    {
        return $action === 'put_on_air' && $result instanceof LiveSession && $result->isHidden() ? 'put_on_air_hidden' : $action;
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private function words(string $key, array $replace = []): string
    {
        $own = 'admin.live_broadcast.show.words.'.$key;

        return (string) __($this->session()?->isShow() === true && Lang::has($own) ? $own : 'admin.live_broadcast.'.$key, $replace);
    }

    /**
     * @return array{hide: string, resume: string}
     */
    private function commandNames(): array
    {
        return ['hide' => $this->words('actions.hide'), 'resume' => $this->words('actions.resume')];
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
        $help = $this->words('state_help.'.$this->stateHelp(), [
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
            && ! $session->isRoom()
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
     * @return array{on: bool, hidden: bool, confirmed: bool, channel: string, choice: int, match: bool, caption: string, music: bool, effects: bool, every: int}
     */
    private function connectionFacts(): array
    {
        $session = $this->activeSession();

        return [
            'on' => $session?->isOn() === true,
            'hidden' => $session?->isHidden() === true,
            'confirmed' => $session?->isConfirmed() === true,
            'channel' => (string) $this->broadcast()->channel()?->updated_at?->getTimestamp(),
            'choice' => (int) $session?->room_choice,
            'match' => $session?->hasMatch() === true,
            'caption' => (string) $session?->caption,
            'music' => $session?->music_on === true,
            'effects' => $session?->effects_on === true,
            'every' => (int) $this->pollInterval() * 1000,
        ];
    }

    private function lockedAtFirst(int $milliseconds): Closure
    {
        return fn (Action $action): Action => $action->extraAttributes([
            'data-live-lock' => $milliseconds,
            'x-bind:disabled' => '$store.liveConfirm?.waiting === true || $store.liveConfirm?.locked',
            'x-bind:data-live-waits' => '$store.liveConfirm?.waiting ? \'yes\' : null',
        ]);
    }

    private function connectionAlert(): ViewContract
    {
        return view('filament.pages.live-broadcast.connection', ['commandNames' => $this->commandNames()]);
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
            : gmdate('H:i:s', max(0, LiveShowMoment::secondsToTheEnd($session) ?? (int) now()->diffInSeconds($session->ends_at, false)));
    }

    private function isPictureLost(): bool
    {
        return $this->session()?->reason === LiveSession::REASON_PICTURE_LOST;
    }

    private function reason(): ?string
    {
        $session = $this->session();
        $reason = (string) $session?->reason;
        $key = 'reasons.'.($session?->isCutShow() === true ? 'show_cut' : $reason);

        return $reason !== '' && Lang::has('admin.live_broadcast.'.$key) ? $this->words($key) : $reason;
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

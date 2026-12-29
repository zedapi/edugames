<?php

use App\Filament\Pages\LiveBroadcast;
use App\Models\AdminAuditLog;
use App\Models\LiveChannel;
use App\Models\LiveSession;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\AdminSecondFactorSession;
use App\Services\Live\LiveBroadcastService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

require_once __DIR__.'/Support.php';

beforeEach(function (): void {
    liveEnable();
    $this->admin = liveAdmin();
    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');
});

function liveCallAction(string $name, array $data = []): void
{
    $page = new LiveBroadcast;
    $page->cacheInteractsWithHeaderActions();
    $action = $page->getAction($name);
    expect($action)->toBeInstanceOf(Action::class);
    $action->call(['data' => $data]);
}

function liveRunAction(string $name): void
{
    $name === 'save_channel'
        ? (new LiveBroadcast)->saveChannel(LIVE_TEST_KEY)
        : liveCallAction($name, ['source' => 'demo', 'locale' => 'uz', 'minutes' => 30]);
}

function liveDocument(): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8"?>'.Livewire::test(LiveBroadcast::class)->html(), LIBXML_NOERROR);

    return new DOMXPath($document);
}

function liveParts(string $query): string
{
    $parts = liveDocument()->query($query);

    return implode("\n", array_map(
        fn (DOMNode $part): string => html_entity_decode((string) $part->ownerDocument?->saveHTML($part), ENT_QUOTES),
        iterator_to_array($parts),
    ));
}

function liveAlerts(): string
{
    return liveParts('//*[@role="alert" and contains(@class, "fi-callout")]');
}

dataset('live actions', ['start', 'hide', 'resume', 'stop', 'save_channel']);

it('starts, hides, shows again and stops from the page', function (): void {
    liveChannel();
    liveSupervisorAcks('card');

    $page = Livewire::test(LiveBroadcast::class)
        ->assertActionVisible('start')
        ->assertActionHidden('hide')
        ->mountAction('start')
        ->assertMountedActionModalSee([
            __('admin.live_broadcast.confirm.start_body', ['channel' => 'EduGames sinov kanali']),
            __('admin.live_broadcast.actions.start'),
        ])
        ->setActionData(['source' => 'demo', 'locale' => 'ru', 'minutes' => 15])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSee(__('admin.live_broadcast.states.starting'));

    $session = LiveSession::query()->sole();
    expect($session->locale)->toBe('ru')
        ->and($session->started_by)->toBe($this->admin->id)
        ->and((int) $session->starts_at->diffInMinutes($session->ends_at))->toBe(15);

    app(LiveBroadcastService::class)->report(liveReport($session));

    $page->call('$refresh')
        ->assertSee(__('admin.live_broadcast.states.on_air'))
        ->assertSee(__('admin.live_broadcast.viewers.game'))
        ->assertSee('8100 kbps')
        ->callAction('hide')
        ->assertNotified(__('admin.live_broadcast.done.hide'))
        ->assertSee(__('admin.live_broadcast.states.hidden'))
        ->assertSee(__('admin.live_broadcast.viewers.card'))
        ->assertDontSee(__('admin.live_broadcast.notices.not_confirmed_body'))
        ->assertActionHidden('hide')
        ->mountAction('resume')
        ->assertMountedActionModalSee([
            __('admin.live_broadcast.confirm.resume_title'),
            __('admin.live_broadcast.confirm.resume_body'),
            __('admin.live_broadcast.actions.resume'),
        ]);
    expect($session->fresh()->isHidden())->toBeTrue();

    $page->callMountedAction()
        ->assertActionVisible('hide')
        ->callAction('stop')
        ->assertSee(__('admin.live_broadcast.states.stopping'))
        ->assertActionHidden('stop')
        ->assertActionHidden('resume');

    expect($session->fresh()->desired)->toBe('off')->and($session->fresh()->revision)->toBe(4);
});

it('says that a hide is not confirmed until the supervisor confirms it', function (): void {
    liveSupervisorDown();
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));

    $page = Livewire::test(LiveBroadcast::class)
        ->callAction('hide')
        ->assertNotified(__('admin.live_broadcast.pending.hide'))
        ->assertNotNotified(__('admin.live_broadcast.done.hide'))
        ->assertSee(__('admin.live_broadcast.notices.not_confirmed_body'))
        ->assertSee(__('admin.live_broadcast.state_help.hidden_pending'))
        ->assertSee(__('admin.live_broadcast.viewers.game'));

    app(LiveBroadcastService::class)->report(liveReport($session->fresh(), ['shown' => 'card']));

    $page->call('$refresh')->assertDontSee(__('admin.live_broadcast.notices.not_confirmed_body'));

    $page->callAction('resume')
        ->assertNotified(__('admin.live_broadcast.pending.resume'))
        ->assertNotNotified(__('admin.live_broadcast.done.resume'))
        ->callAction('stop')
        ->assertNotified(__('admin.live_broadcast.done.stop'));
});

it('keeps Hide at hand and sends it once more until the hide is confirmed', function (): void {
    $sent = [];
    Http::fake(function (Request $request) use (&$sent) {
        $sent[] = $request->data()['session'];

        return liveSigned(['applied' => true, 'shown' => count($sent) > 1 ? 'card' : 'game'])($request);
    });
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));

    $page = Livewire::test(LiveBroadcast::class)
        ->callAction('hide')
        ->assertDispatched('live-command-done', command: 'hide')
        ->assertActionVisible('hide')
        ->assertActionHidden('resume');
    $revision = $session->fresh()->revision;

    $page->callAction('hide')
        ->assertActionHidden('hide')
        ->assertActionVisible('resume')
        ->assertNotified(__('admin.live_broadcast.done.hide'));

    expect($sent)->toHaveCount(2)
        ->and(array_column($sent, 'hidden'))->toBe([true, true])
        ->and(array_column($sent, 'revision'))->toBe([$revision, $revision])
        ->and($session->fresh()->isHidden())->toBeTrue();
});

it('names the command on the buttons of each dialog', function (string $action): void {
    liveSupervisorAcks('card');
    $action === 'start' ? liveChannel() : app(LiveBroadcastService::class)->report(liveReport(liveSession()));
    $action === 'resume' && app(LiveBroadcastService::class)->hide($this->admin);

    $dialog = Livewire::test(LiveBroadcast::class)->mountAction($action)->instance()->getMountedAction();

    expect($dialog?->getModalSubmitActionLabel())->toBe(__('admin.live_broadcast.actions.'.$action))
        ->and($dialog?->getModalCancelActionLabel())->toBe(__('admin.live_broadcast.actions.back'))
        ->and((string) $dialog?->getModalContentFooter()?->render())->toContain(e(__('admin.live_broadcast.connection.lost_title')));
})->with(['start', 'resume', 'stop']);

it('tells the browser about a command only when it was carried out', function (): void {
    liveSupervisorDown();
    liveSession();

    Livewire::test(LiveBroadcast::class)
        ->mountAction('stop')
        ->assertNotDispatched('live-command-done')
        ->unmountAction()
        ->call('saveChannel', 'another-key-1234')
        ->assertNotDispatched('live-command-done')
        ->callAction('hide')
        ->assertDispatched('live-command-done', command: 'hide');
});

it('locks the button that confirms a dialog at first, the longest for the game', function (string $action, int $time): void {
    $action === 'start' ? liveChannel() : liveSession();
    liveSupervisorAcks('card');
    $action === 'resume' && app(LiveBroadcastService::class)->hide($this->admin);

    Livewire::test(LiveBroadcast::class)
        ->mountAction($action)
        ->assertMountedActionModalSeeHtml('data-live-lock="'.$time.'"')
        ->assertMountedActionModalSeeHtml('x-bind:disabled="$store.liveConfirm?.waiting === true || $store.liveConfirm?.locked"');
})->with([['start', 800], ['resume', 2000], ['stop', 800]]);

it('announces a confirmed showing of the game as done', function (): void {
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));
    Http::fake(['*' => liveInTurn(
        liveSigned(['applied' => true, 'shown' => 'card']),
        liveSigned(['applied' => true, 'shown' => 'game']),
    )]);

    Livewire::test(LiveBroadcast::class)
        ->callAction('hide')
        ->callAction('resume')
        ->assertNotified(__('admin.live_broadcast.done.resume'))
        ->assertDontSee(__('admin.live_broadcast.notices.not_confirmed_body'));
});

it('takes the warning away once the command is confirmed or replaced', function (): void {
    liveSupervisorDown();
    $session = liveSession();
    $broadcast = app(LiveBroadcastService::class);
    $broadcast->report(liveReport($session));

    $page = Livewire::test(LiveBroadcast::class)->callAction('hide');
    $hide = $page->get('pendingNotice');
    expect($hide)->toBeString();
    $page->call('$refresh')->assertNotDispatched('close-notification')->assertSet('pendingNotice', $hide);

    $broadcast->report(liveReport($session->fresh(), ['shown' => 'card']));
    $page->call('$refresh')->assertDispatched('close-notification', id: $hide)->assertSet('pendingNotice', null);
    $page->call('$refresh')->assertNotDispatched('close-notification');

    $page->callAction('resume')->assertNotDispatched('close-notification');
    $resume = $page->get('pendingNotice');
    $page->callAction('hide')->assertDispatched('close-notification', id: $resume);
    $again = $page->get('pendingNotice');
    expect(array_unique([$hide, $resume, $again]))->toHaveCount(3);

    $session->fresh()->update(['active_slot' => null, 'phase' => 'ended']);
    $page->call('$refresh')->assertDispatched('close-notification', id: $again)->assertSet('pendingNotice', null);
});

it('marks the notice it later closes with the id of the sent notification', function (): void {
    liveSupervisorDown();
    liveSession();
    $page = Livewire::test(LiveBroadcast::class)->callAction('hide');

    app(NotificationMailbox::class)->flush();
    expect(array_column(app(NotificationMailbox::class)->pull(), 'id'))->toBe([$page->get('pendingNotice')]);
});

it('stops claiming that the picture is on air once the reports stop', function (bool $hidden): void {
    $this->freezeSecond();
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));
    liveSupervisorAcks('card');
    $hidden && app(LiveBroadcastService::class)->hide($this->admin);
    $claim = __('admin.live_broadcast.state_help.'.($hidden ? 'hidden' : 'on_air'));

    $this->travel(10)->seconds();
    $page = Livewire::test(LiveBroadcast::class)->assertSee($claim);

    $this->travel(1)->seconds();
    $page->call('$refresh')
        ->assertDontSee($claim)
        ->assertSee(__('admin.live_broadcast.state_help.unknown', ['count' => 11]))
        ->assertSeeHtml(LiveBroadcast::STUDIO_URL)
        ->assertActionVisible($hidden ? 'resume' : 'hide')
        ->assertActionVisible('stop');
    expect($session->fresh()->state())->toBe('unknown');

    app(LiveBroadcastService::class)->report(liveReport($session->fresh(), ['shown' => $hidden ? 'card' : 'game']));
    $page->call('$refresh')->assertSee($claim);
})->with(['shown' => false, 'hidden' => true]);

it('shows a supervisor restart as another attempt although no reason is known', function (): void {
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));
    app(LiveBroadcastService::class)->report(liveReport($session, ['phase' => 'starting', 'shown' => null, 'first_frame_at' => null]));

    Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.states.retrying'))
        ->assertSee(__('admin.live_broadcast.state_help.reconnecting'))
        ->assertDontSee(__('admin.live_broadcast.state_help.starting'))
        ->assertDontSee(__('admin.live_broadcast.state_help.retrying'));
});

it('gives the preview a new root when its picture is another one or goes away', function (): void {
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));
    $page = Livewire::test(LiveBroadcast::class)
        ->assertSeeHtml('wire:key="live-preview-picture"')
        ->assertDontSeeHtml('preview?shown=card');

    app(LiveBroadcastService::class)->report(liveReport($session->fresh(), ['shown' => 'card']));
    $page->call('$refresh')
        ->assertSeeHtml('wire:key="live-preview-card"')
        ->assertSeeHtml('preview?shown=card')
        ->assertDontSeeHtml('preview?t=');

    $session->update(['active_slot' => null, 'phase' => 'ended']);
    $page->call('$refresh')
        ->assertSeeHtml('wire:key="live-preview-empty"')
        ->assertDontSeeHtml('wire:key="live-preview-picture"');
});

it('opens, stops and takes a new key while the stored key cannot be read', function (): void {
    liveSupervisorDown();
    $session = liveSession();
    liveUnreadableKey();

    $page = Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.channel.key_missing'))
        ->callAction('stop');
    expect($session->fresh()->desired)->toBe('off');

    $session->fresh()->update(['active_slot' => null, 'phase' => 'ended']);
    $page->call('$refresh')
        ->assertActionDisabled('start')
        ->call('saveChannel', LIVE_TEST_KEY)
        ->assertHasNoErrors()
        ->assertSee(__('admin.live_broadcast.channel.key_saved', ['ending' => 'wxyz']))
        ->assertActionEnabled('start');
});

it('shows a restart as another attempt with its reason and not as a first start', function (): void {
    $session = liveSession();
    $first = __('admin.live_broadcast.state_help.starting');
    $again = __('admin.live_broadcast.state_help.retrying');
    $report = fn (array $overrides) => app(LiveBroadcastService::class)->report(liveReport($session, $overrides));

    $report(['phase' => 'starting', 'shown' => null, 'first_frame_at' => null]);
    $page = Livewire::test(LiveBroadcast::class)->assertSee($first)->assertDontSee($again);

    $report(['phase' => 'starting', 'shown' => null, 'reason' => 'output_closed']);
    $page->call('$refresh')
        ->assertSee(__('admin.live_broadcast.states.retrying'))
        ->assertSee($again)
        ->assertSee(__('admin.live_broadcast.reasons.output_closed'))
        ->assertDontSee($first);

    $report(['phase' => 'live']);
    $page->call('$refresh')
        ->assertSee(__('admin.live_broadcast.states.on_air'))
        ->assertDontSee($again);
});

it('has a text for every reason the supervisor can send', function (string $locale): void {
    foreach ([
        'stopped', 'ends_at', 'disabled', 'control_lost', 'session_replaced', 'encoder_unstable',
        'card_unavailable', 'source_unsupported', 'output_unavailable', 'output_refused',
        'output_unreachable', 'output_timeout', 'output_closed', 'tls_refused', 'relay_failed',
        'encoder_silent', 'encoder_missing', 'encoder_stalled', 'encoder_exit',
        LiveSession::REASON_SUPERVISOR_LOST, LiveSession::REASON_PICTURE_LOST,
    ] as $reason) {
        expect(Lang::hasForLocale('admin.live_broadcast.reasons.'.$reason, $locale))->toBeTrue($reason);
    }
})->with(['uz', 'en']);

it('warns that the picture of the game keeps breaking off', function (): void {
    $session = liveSession();
    $text = __('admin.live_broadcast.reasons.picture_lost');
    $warning = fn (): string => liveParts('//*[contains(@class, "fi-color-warning")][contains(., "'.$text.'")]');

    app(LiveBroadcastService::class)->report(liveReport($session, ['shown' => 'card', 'reason' => 'picture_lost']));
    expect($warning())->toContain($text);
    Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.states.on_air'))
        ->assertDontSee(__('admin.live_broadcast.states.retrying'));

    app(LiveBroadcastService::class)->report(liveReport($session));
    expect($warning())->toBe('')->and(liveParts('//main'))->not->toContain($text);
});

it('sends the owner to YouTube Studio when the supervisor was lost', function (): void {
    $session = liveSession();
    $session->update([
        'active_slot' => null, 'desired' => 'off', 'phase' => 'failed',
        'reason' => 'supervisor_lost', 'ended_at' => now(),
    ]);

    Livewire::test(LiveBroadcast::class)
        ->assertSee(__('admin.live_broadcast.states.failed'))
        ->assertSee(__('admin.live_broadcast.viewers.unknown'))
        ->assertSee(__('admin.live_broadcast.notices.supervisor_lost_title'))
        ->assertSee(__('admin.live_broadcast.reasons.supervisor_lost'))
        ->assertSee(__('admin.live_broadcast.state_help.supervisor_lost'))
        ->assertDontSee(__('admin.live_broadcast.state_help.failed'));

    expect(liveAlerts())->toContain(__('admin.live_broadcast.notices.supervisor_lost_body'))
        ->toContain('href="https://studio.youtube.com" target="_blank" rel="noopener noreferrer"');
});

it('links YouTube Studio in the notice about a silent supervisor', function (): void {
    liveSession();
    $this->travel(LiveSession::SILENT_AFTER_SECONDS)->seconds();

    expect(liveAlerts())->toContain(__('admin.live_broadcast.notices.silent_body'))
        ->toContain('href="https://studio.youtube.com" target="_blank" rel="noopener noreferrer"');
});

it('names the farewell picture only while the supervisor is ending the broadcast', function (): void {
    liveSupervisorDown();
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));

    $page = Livewire::test(LiveBroadcast::class)
        ->callAction('stop')
        ->assertSee(__('admin.live_broadcast.states.stopping'))
        ->assertDontSee(__('admin.live_broadcast.viewers.farewell'));

    app(LiveBroadcastService::class)->report(liveReport($session->fresh(), ['phase' => 'stopping']));
    $page->call('$refresh')->assertSee(__('admin.live_broadcast.viewers.farewell'));
});

it('tells screen readers what changed but not how much time is left', function (): void {
    $this->freezeSecond();
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));
    $status = fn (): string => liveParts('//*[@role="status" and contains(@class, "admin-dash-sr-only")]');
    $onAir = $status();

    expect($onAir)->toContain(__('admin.live_broadcast.states.on_air'))->toContain(__('admin.live_broadcast.viewers.game'));

    $this->travel(5)->seconds();
    expect($status())->toBe($onAir);

    liveSupervisorAcks('card');
    app(LiveBroadcastService::class)->hide($this->admin);
    expect($status())->toContain(__('admin.live_broadcast.states.hidden'))->toContain(__('admin.live_broadcast.viewers.card'));
});

it('hands the browser the facts it needs to judge a lost command', function (): void {
    $facts = fn (): array => json_decode((string) liveDocument()->query('//*[@data-live-facts]')->item(0)?->getAttribute('data-live-facts'), true);

    expect($facts())->toBe(['on' => false, 'hidden' => false, 'confirmed' => false, 'channel' => '', 'choice' => 0, 'match' => false, 'caption' => '', 'music' => false, 'effects' => false, 'every' => 10000]);

    liveSupervisorDown();
    $session = liveSession();
    app(LiveBroadcastService::class)->report(liveReport($session));
    app(LiveBroadcastService::class)->hide($this->admin);
    $channel = (string) LiveChannel::query()->sole()->updated_at->getTimestamp();

    expect($facts())->toBe(['on' => true, 'hidden' => true, 'confirmed' => false, 'channel' => $channel, 'choice' => 0, 'match' => false, 'caption' => '', 'music' => true, 'effects' => true, 'every' => 2000])
        ->and((new LiveBroadcast)->hasErrorNotifications())->toBeFalse()
        ->and(liveParts('//*[@data-live-facts]//*[@role="alert"]'))->toContain(__('admin.live_broadcast.connection.lost_title'))
        ->toContain(__('admin.live_broadcast.connection.error_title'))
        ->toContain(__('admin.live_broadcast.connection.channel_unknown'))
        ->toContain('href="https://studio.youtube.com" target="_blank" rel="noopener noreferrer"')
        ->toContain(__('admin.live_broadcast.connection.match_unknown'));

    $session->fresh()->update(['source' => 'room', 'room_choice' => 3, 'room_mark' => LIVE_TEST_ROOM, 'caption' => 'Final']);
    expect($facts())->toMatchArray(['choice' => 3, 'match' => true, 'caption' => 'Final']);
});

it('keeps the page and its facts fresh behind an open dialog', function (): void {
    liveSupervisorDown();
    $session = liveSession();
    $page = Livewire::test(LiveBroadcast::class)->mountAction('stop');
    $session->fresh()->update(['source' => 'room', 'room_choice' => 4, 'room_mark' => LIVE_TEST_ROOM]);

    $page->call('$refresh');

    expect(html_entity_decode((string) ($page->effects['html'] ?? ''), ENT_QUOTES))->toContain('"choice":4,"match":true');
});

it('does not offer a start while the feature is off or no key is stored', function (): void {
    Livewire::test(LiveBroadcast::class)
        ->assertActionDisabled('start')
        ->assertSee(__('admin.live_broadcast.channel.key_missing'))
        ->assertSee(__('admin.live_broadcast.notices.no_key_title'))
        ->assertSeeHtml('href="#live-stream-key"');

    $session = liveSession();
    config()->set('live.enabled', false);
    Livewire::test(LiveBroadcast::class)->assertActionHidden('start')->assertActionVisible('hide')->assertActionVisible('stop');

    $session->update(['active_slot' => null, 'phase' => 'ended']);
    $this->get('/admin/live-broadcast')->assertNotFound();
    expect(LiveBroadcast::shouldRegisterNavigation())->toBeFalse();

    config()->set('live.enabled', true);
    $this->get('/admin/live-broadcast')->assertOk();
    expect(LiveBroadcast::shouldRegisterNavigation())->toBeTrue();
});

it('loads its script with the nonce of each answer', function (): void {
    $nonces = [];

    foreach ([1, 2] as $visit) {
        $response = $this->get('/admin/live-broadcast')->assertOk();
        preg_match("/script-src [^;]*'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy'), $policy);
        preg_match_all('#<script[^>]*/live-broadcast-[^>]*>#', (string) $response->getContent(), $scripts);

        expect($scripts[0])->toHaveCount(1)
            ->and($scripts[0][0])->toContain('nonce="'.$policy[1].'"');
        $nonces[] = $policy[1];
    }

    expect($nonces[0])->not->toBe($nonces[1]);
});

it('closes the page to an admin without the permission', function (): void {
    $this->actingAs(liveAdmin(['admin_access', 'games_manage']), 'admin');

    $this->get('/admin/live-broadcast')->assertForbidden();
    expect(LiveBroadcast::canAccess())->toBeFalse()->and(LiveBroadcast::shouldRegisterNavigation())->toBeFalse();
});

it('grants the permission to the superadmin role only', function (): void {
    expect(config('admin.protected_permissions'))->toContain('live.manage');

    foreach (['superadmin' => true, 'admin' => false, 'operator' => false, 'user' => false] as $role => $granted) {
        $user = User::factory()->create();
        $user->assignRole(config('admin.roles.'.$role));
        expect($user->fresh()->hasAdminPermission('live.manage'))->toBe($granted, $role)
            ->and(Role::findByName(config('admin.roles.'.$role), 'web')->hasPermissionTo('live.manage'))->toBe($granted, $role);
    }
});

it('refuses each action on its own to an admin without the permission', function (string $action): void {
    liveSupervisorDown();
    $action === 'start' || $action === 'save_channel' ? liveChannel() : liveSession();
    $action === 'resume' && app(LiveBroadcastService::class)->hide($this->admin);
    $sessions = LiveSession::query()->get()->toArray();
    $audits = AdminAuditLog::query()->count();
    $this->actingAs(liveAdmin(['admin_access', 'games_manage']), 'admin');

    expect(fn () => liveRunAction($action))->toThrow(HttpException::class);
    expect(LiveSession::query()->get()->toArray())->toBe($sessions)
        ->and(AdminAuditLog::query()->count())->toBe($audits);
})->with('live actions');

it('refuses each action to an impersonated session', function (string $action): void {
    liveSupervisorDown();
    $action === 'start' || $action === 'save_channel' ? liveChannel() : liveSession();
    $action === 'resume' && app(LiveBroadcastService::class)->hide($this->admin);
    $sessions = LiveSession::query()->get()->toArray();

    $impersonator = User::factory()->create();
    session()->put(AdminImpersonationService::SESSION_IMPERSONATOR_ID, $impersonator->id);
    request()->setLaravelSession(session()->driver());

    expect(fn () => liveRunAction($action))->toThrow(HttpException::class);
    expect(LiveSession::query()->get()->toArray())->toBe($sessions)
        ->and(AdminAuditLog::query()->latest('id')->first())
        ->action->toBe('user.impersonation_critical_action_blocked')
        ->actor_user_id->toBe($impersonator->id);
})->with('live actions');

it('saves the channel and never sends the key back', function (): void {
    $page = Livewire::test(LiveBroadcast::class)
        ->fillForm(['label' => 'Kanal', 'watch_url' => 'https://www.youtube.com/@edugames'])
        ->call('saveChannel', '  '.LIVE_TEST_KEY.' ')
        ->assertHasNoErrors()
        ->assertDispatched('live-channel-saved')
        ->assertDontSee(__('admin.live_broadcast.notices.no_key_title'))
        ->assertSee(__('admin.live_broadcast.channel.key_saved', ['ending' => 'wxyz']));

    $channel = LiveChannel::query()->sole();
    expect($channel->stream_key)->toBe(LIVE_TEST_KEY)
        ->and($channel->label)->toBe('Kanal')
        ->and($channel->updated_by)->toBe($this->admin->id);

    $rendered = $page->html().json_encode($page->snapshot).json_encode($page->effects)
        .$this->get('/admin/live-broadcast')->assertOk()->getContent();
    expect($rendered)->not->toContain(LIVE_TEST_KEY)
        ->not->toContain('efgh-ijkl')
        ->not->toContain((string) $channel->getRawOriginal('stream_key'));

    $page->call('saveChannel', '')->assertHasNoErrors();
    expect(LiveChannel::query()->sole()->stream_key)->toBe(LIVE_TEST_KEY);
});

it('refuses a bad key without repeating it and says so until the next save', function (string $key, string $message): void {
    $page = Livewire::test(LiveBroadcast::class)
        ->fillForm(['label' => 'Kanal'])
        ->call('saveChannel', $key)
        ->assertNotDispatched('live-channel-saved')
        ->assertSee(__('admin.live_broadcast.channel.'.$message))
        ->call('$refresh')
        ->call('$refresh')
        ->assertSee(__('admin.live_broadcast.channel.'.$message));

    expect(LiveChannel::query()->count())->toBe(0);

    if ($key !== '') {
        expect($page->html().json_encode($page->snapshot))->not->toContain($key);
    }

    $page->call('saveChannel', LIVE_TEST_KEY)
        ->assertDispatched('live-channel-saved')
        ->assertDontSee(__('admin.live_broadcast.channel.'.$message));
})->with([
    'missing' => ['', 'key_required'],
    'with a path' => ['secret-part/../other', 'key_invalid'],
]);

it('says how a watch link must begin', function (): void {
    Livewire::test(LiveBroadcast::class)
        ->fillForm(['label' => 'Kanal', 'watch_url' => 'http://www.youtube.com/@edugames'])
        ->call('saveChannel', LIVE_TEST_KEY)
        ->assertHasFormErrors(['watch_url'])
        ->assertSee(__('admin.live_broadcast.channel.watch_url_invalid'));

    expect(LiveChannel::query()->count())->toBe(0);
});

it('refuses to save the channel while a session is active', function (): void {
    liveSession();

    Livewire::test(LiveBroadcast::class)
        ->assertFormFieldDisabled('label')
        ->assertFormFieldDisabled('ingest_url')
        ->assertFormFieldDisabled('watch_url')
        ->assertSeeHtml('wire:key="live-key-locked"')
        ->fillForm(['label' => 'Boshqa'])
        ->call('saveChannel', 'another-key-1234')
        ->assertNotified(__('admin.live_broadcast.refusals.channel_in_use'))
        ->assertNotDispatched('live-channel-saved');

    expect(LiveChannel::query()->sole()->stream_key)->toBe(LIVE_TEST_KEY);
});

it('proxies the preview to a permitted admin only', function (): void {
    $picture = "\xFF\xD8\xFF".'picture';
    Http::fake(['127.0.0.1:3401/preview.jpg' => liveSigned($picture)]);

    $this->get('/admin/live-broadcast/preview')->assertNotFound();
    Http::assertNothingSent();

    liveSession();
    $response = $this->get('/admin/live-broadcast/preview')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($response->getContent())->toBe($picture)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Live-Signature'));

    $card = $this->get('/admin/live-broadcast/preview?shown=card')->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($card->getContent())->toBe(file_get_contents(base_path('realtime/live/card.png')))
        ->and((string) $card->headers->get('Cache-Control'))->toContain('no-store');
    Http::assertSentCount(1);

    $this->actingAs(liveAdmin(['admin_access']), 'admin');
    $this->get('/admin/live-broadcast/preview')->assertForbidden();
    $this->get('/admin/live-broadcast/preview?shown=card')->assertForbidden();

    auth('admin')->logout();
    $this->get('/admin/live-broadcast/preview')->assertRedirect();
});

it('refuses the preview to an admin who has not passed the second factor', function (): void {
    Http::fake(['*' => liveSigned("\xFF\xD8\xFF".'picture')]);
    liveSession();
    $this->get('/admin/live-broadcast/preview')->assertOk();

    app(AdminSecondFactorSession::class)->forget(session()->driver());
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake();

    $this->get('/admin/live-broadcast/preview')->assertRedirect('/admin/login');
    Http::assertNothingSent();
    expect(auth('admin')->check())->toBeFalse();
});

it('refuses a page action to an admin who has not passed the second factor', function (bool $passed): void {
    liveSupervisorDown();
    $session = liveSession();
    $page = $this->get('/admin/live-broadcast')->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page, $found);
    $snapshot = collect($found[1])
        ->map(fn (string $value): string => htmlspecialchars_decode($value, ENT_QUOTES))
        ->sole(fn (string $value): bool => json_decode($value, true)['memo']['name'] === LiveBroadcast::class);
    $passed || app(AdminSecondFactorSession::class)->forget(session()->driver());
    Livewire::flushState();

    $response = $this->withHeaders(['X-Livewire' => 'true'])->postJson(EndpointResolver::updatePath(), [
        '_token' => csrf_token(),
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => 'mountAction', 'params' => ['hide'], 'metadata' => []]]]],
    ]);

    $passed ? $response->assertOk() : $response->assertRedirect('/admin/login');
    expect($session->fresh()->isHidden())->toBe($passed);
})->with(['passed' => true, 'not passed' => false]);

it('answers 404 when the supervisor has no picture', function (Closure $fake): void {
    $fake();
    liveSession();

    $this->get('/admin/live-broadcast/preview')->assertNotFound();
})->with([
    'unreachable' => [fn () => liveSupervisorDown()],
    'not found' => [fn () => Http::fake(['*' => liveSigned('', 404)])],
    'not a picture' => [fn () => Http::fake(['*' => liveSigned('<html>')])],
    'not signed' => [fn () => Http::fake(['*' => Http::response("\xFF\xD8\xFF".'picture')])],
    'signed with the key of the game server' => [fn () => Http::fake(['*' => liveSigned("\xFF\xD8\xFF".'picture', label: 'live-game:v2')])],
]);

it('translates every state the page can show', function (string $locale): void {
    foreach (['off', 'starting', 'retrying', 'unknown', 'on_air', 'hidden', 'stopping', 'ended', 'failed'] as $state) {
        expect(Lang::hasForLocale('admin.live_broadcast.states.'.$state, $locale))->toBeTrue()
            ->and(Lang::hasForLocale('admin.live_broadcast.state_help.'.$state, $locale))->toBeTrue();
    }

    foreach (['state_help.hidden_pending', 'state_help.reconnecting', 'state_help.supervisor_lost', 'viewers.farewell', 'pending.hide', 'pending.resume'] as $key) {
        expect(Lang::hasForLocale('admin.live_broadcast.'.$key, $locale))->toBeTrue($key);
    }

    expect(array_keys(Arr::dot(Lang::get('admin.live_broadcast', [], $locale))))
        ->toEqualCanonicalizing(array_keys(Arr::dot(Lang::get('admin.live_broadcast', [], 'en'))));

    $source = file_get_contents(app_path('Services/Live/LiveBroadcastService.php'));
    preg_match_all("/(?:refuseIf\(.+, |LiveBroadcastRefused\()'([a-z_]+)'\)/", $source, $reasons);
    expect($reasons[1])->not->toBeEmpty();

    foreach (array_unique($reasons[1]) as $reason) {
        expect(Lang::hasForLocale('admin.live_broadcast.refusals.'.$reason, $locale))->toBeTrue($reason);
    }
})->with(['uz', 'en']);

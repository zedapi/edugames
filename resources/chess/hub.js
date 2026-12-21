import './base.css';
import './online.css';
import {bootData, fillTemplate, h, learningStrings, revealActiveTab, translator} from './dom.js';
import {getConnection} from './socket.js';
import {avatar, createStatusBanner, emptyState, glyph, leagueName, onlineTranslator, readStored, readVisible, refusalText, whenText, writeStored} from './online-kit.js';
import {BOT_OFFER_MS, QUEUE_CONTROLS, ROOM_CONTROLS, cleanCode, formatClock, leagueFor, leagueProgress, nextLeague, parseFen, queueWindowText, ratingClassOf, ratingText, readRating, remainingFrom, squareCoords, validCode} from './online-logic.js';
import lessonData from './lessons.json' with {type: 'json'};
import {createBotSetup, pieceUse} from './bot-setup.js';

const boot = bootData();
const t = onlineTranslator();
const learning = translator(learningStrings());
const CONTROL_KEY = 'chess-hub-control';
const VISIBLE_KEY = 'chess-hub-visible';
const CLOCK_CARD_CONTROLS = ['5+3', '10+0'];
const COLORS = ['white', 'black', 'random'];

const SETUP_TABS = ['online', 'friend', 'computer'];
const HERO_FEN = 'r1bqk2r/pppp1ppp/2n2n2/2b1p3/2B1P3/5N2/PPPP1PPP/RNBQ1RK1';

const mount = document.querySelector('[data-chess-page="hub"]');

function params() {
    return new URLSearchParams(window.location.search);
}

function setupHost(tab) {
    return document.querySelector(`[data-chess-panel="${tab}"]`);
}

function addressedTab() {
    const wanted = params().get('setup');
    return SETUP_TABS.includes(wanted) ? wanted : null;
}

function setupAddress(tab) {
    const query = params();
    if (tab) {
        query.set('setup', tab);
    } else {
        query.delete('setup');
    }
    const text = query.toString();
    return `${window.location.pathname}${text === '' ? '' : `?${text}`}`;
}

function openSetup(tab) {
    window.dispatchEvent(new CustomEvent('chess-setup:open', {detail: {tab}}));
}

function closeSetup() {
    window.dispatchEvent(new CustomEvent('app:close-modal'));
}

function trackSetup(initial) {
    let open = initial;
    window.addEventListener('chess-setup:state', (event) => {
        const detail = event.detail || {};
        if (!detail.open) {
            open = null;
            window.history.replaceState({}, '', setupAddress(null));
            return;
        }
        open = detail.tab || open || SETUP_TABS[0];
        const address = setupAddress(open);
        if (addressedTab() === open) {
            window.history.replaceState({chessSetup: open}, '', address);
        } else {
            window.history.pushState({chessSetup: open}, '', address);
        }
    });
    window.addEventListener('chess-setup:tab', (event) => {
        if (!open) {
            return;
        }
        open = event.detail.tab;
        window.history.replaceState({chessSetup: open}, '', setupAddress(open));
    });
    window.addEventListener('popstate', () => {
        const wanted = addressedTab();
        open = wanted;
        if (wanted) {
            openSetup(wanted);
        } else {
            closeSetup();
        }
    });
    if (open) {
        openSetup(open);
    }
}

function initialControl() {
    const wanted = params().get('control') || readStored(CONTROL_KEY, '5+3');
    return QUEUE_CONTROLS.includes(wanted) ? wanted : '5+3';
}

function controlLabel(control) {
    return control === 'none' ? t('controls.none') : control;
}

function controlCards(state, onPick) {
    const group = h('div', {class: 'chess-clocks', role: 'radiogroup', 'aria-label': t('hub.pick_time')});
    QUEUE_CONTROLS.forEach((control) => {
        const input = h('input', {type: 'radio', name: 'chess-control', value: control, class: 'chess-clock-card__input', checked: state.control === control});
        input.addEventListener('change', () => onPick(control));
        group.append(h('label', {class: 'chess-clock-card'}, input, h('span', {class: 'chess-clock-card__face'}, h('span', {class: 'chess-clock-card__name'}, control), h('span', {class: 'chess-clock-card__text'}, t(`controls.${control}`)))));
    });
    return group;
}

function miniBoard(fen, stars = [], extraClass = '') {
    const grid = h('div', {class: `chess-mini${extraClass ? ` ${extraClass}` : ''}`, 'aria-hidden': 'true'});
    for (let rank = 7; rank >= 0; rank -= 1) {
        for (let file = 0; file < 8; file += 1) {
            grid.append(h('span', {class: `chess-mini__sq chess-mini__sq--${(file + rank) % 2 === 0 ? 'dark' : 'light'}`, 'data-sq': `${file}${rank}`}));
        }
    }
    const place = (file, rank) => grid.children[(7 - rank) * 8 + file];
    parseFen(fen).forEach((entry) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 40 40');
        svg.setAttribute('class', 'chess-mini__piece');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `/assets/chess/board/pieces.svg#${entry.piece}`);
        svg.append(use);
        place(entry.file, entry.rank).append(svg);
    });
    stars.forEach((square) => {
        const at = squareCoords(square);
        place(at.file, at.rank).append(h('span', {class: 'chess-mini__dot'}));
    });
    return grid;
}

function lessonMini(slug) {
    const lesson = lessonData.lessons.find((entry) => entry.slug === slug);
    const task = lesson ? lesson.tasks[0] : null;
    return task ? miniBoard(task.fen, task.stars || []) : null;
}

function modeButtons(disabled = false) {
    const tiles = [
        {tab: 'friend', icon: 'users', title: t('hub.friend'), text: t('hub.mode_friend_text')},
        {tab: 'computer', icon: 'robot', title: t('hub.computer'), text: t('hub.mode_computer_text')},
    ];
    return tiles.map((tile) => h(
        'button',
        {type: 'button', class: 'chess-mode', disabled, onClick: () => openSetup(tile.tab)},
        h('span', {class: 'chess-mode__icon'}, glyph(tile.icon)),
        h('span', {class: 'chess-mode__text'}, h('span', {class: 'chess-mode__title'}, tile.title), h('span', {class: 'chess-mode__meta'}, tile.text)),
    ));
}

function modeTiles(disabled = false) {
    return h('div', {class: 'chess-modes'}, ...modeButtons(disabled));
}

function heroSection(title, text, body) {
    return h(
        'section',
        {class: 'chess-hero'},
        h('div', {class: 'chess-hero__body'}, h('h2', {class: 'chess-hero__title'}, title), h('p', {class: 'chess-hero__text'}, text), body),
        h('div', {class: 'chess-hero__art'}, miniBoard(HERO_FEN, [], 'chess-mini--hero')),
    );
}

function lessonCard(data) {
    const next = data.nextLesson;
    if (!next) {
        return h(
            'section',
            {class: 'chess-card'},
            h('h2', {class: 'chess-card__title'}, t('hub.lessons_done_title')),
            h('p', {class: 'chess-card__text'}, t('hub.lessons_done_text')),
            h('a', {class: 'chess-btn', href: boot.urls.learn}, glyph('book-open'), t('hub.all_lessons')),
        );
    }
    const mini = lessonMini(next.slug);
    return h(
        'section',
        {class: 'chess-card'},
        h(
            'div',
            {class: 'chess-card__row'},
            h('h2', {class: 'chess-card__title'}, t('hub.lesson_title', {n: next.index, title: learning(`lessons.${next.slug}.title`)})),
            h('span', {class: 'chess-card__meta'}, t('hub.lesson_progress', {done: next.done, total: next.total})),
        ),
        h(
            'div',
            {class: 'chess-lesson-card'},
            mini,
            h('div', {class: 'chess-lesson-card__text'}, h('p', {class: 'chess-card__text'}, learning(`lessons.${next.slug}.intro`)), h('a', {class: 'chess-btn', href: fillTemplate(boot.urls.lesson, next.slug)}, t(next.done > 0 ? 'hub.continue' : 'hub.start'))),
        ),
    );
}

function arenaCard(data) {
    const arena = (data.arenas || [])[0];
    if (!arena) {
        return h(
            'section',
            {class: 'chess-card chess-card--row'},
            h('span', {class: 'chess-card__glyph'}, glyph('trophy')),
            h('div', {class: 'chess-card__grow'}, h('p', {class: 'chess-card__title'}, t('hub.arena_none_title')), h('p', {class: 'chess-card__meta'}, t('hub.arena_none_text'))),
            h('a', {class: 'chess-link', href: boot.urls.arenas}, t('hub.arena_all')),
        );
    }
    const when = arena.status === 'running' ? t('hub.arena_running', {control: arena.control}) : `${whenText(arena.startsAt)}, ${arena.control}`;
    return h(
        'section',
        {class: 'chess-card chess-card--row'},
        h('span', {class: 'chess-card__glyph'}, glyph('trophy')),
        h('div', {class: 'chess-card__grow'}, h('p', {class: 'chess-card__title'}, arena.title), h('p', {class: 'chess-card__meta'}, when)),
        h('a', {class: 'chess-link', href: fillTemplate(boot.urls.arena, arena.id)}, t('hub.arena_view')),
    );
}

function rulesBlock() {
    const items = ['how', 'rating', 'friend', 'clock'];
    return h(
        'section',
        {class: 'chess-rules'},
        h('h2', {class: 'chess-rules__title'}, t('rules.title')),
        ...items.map((key) => h('details', {class: 'chess-rules__item'}, h('summary', {}, t(`rules.${key}.q`)), h('p', {}, t(`rules.${key}.a`)))),
    );
}

function mountGuest() {
    const state = {control: initialControl()};
    const data = boot.data || {};
    const startBox = h('div', {class: 'chess-start'});

    function playUrl(extra) {
        const query = new URLSearchParams({control: state.control, ...extra});
        return `${boot.urls.play}?${query.toString()}`;
    }

    const panelFind = h('a', {class: 'chess-btn chess-btn--primary chess-btn--block', href: playUrl({}), 'data-chess-setup-focus': 'online'}, glyph('search'), t('hub.find'));

    function paintStart() {
        startBox.replaceChildren(
            h('a', {class: 'chess-btn chess-btn--primary chess-btn--block chess-btn--tall', href: playUrl({})}, glyph('search'), t('hub.find')),
            h(
                'div',
                {class: 'chess-start__more'},
                h('p', {class: 'chess-start__meta'}, t('hub.ready', {control: controlLabel(state.control)})),
                h('button', {type: 'button', class: 'chess-btn chess-btn--quiet chess-btn--compact', onClick: () => openSetup('online')}, glyph('settings'), t('setup.open')),
            ),
        );
    }

    function guestPanel(host, title, href, label) {
        if (!host) {
            return;
        }
        host.replaceChildren(
            h('h3', {class: 'chess-setup__title'}, title),
            h('p', {class: 'chess-setup__text'}, t('setup.guest_text')),
            h('a', {class: 'chess-btn chess-btn--soft chess-btn--block', href}, glyph('login'), label),
        );
    }

    function paintPanels() {
        const online = setupHost('online');
        if (online) {
            online.replaceChildren(
                h('h3', {class: 'chess-setup__title'}, t('hub.pick_time')),
                controlCards(state, (control) => {
                    state.control = control;
                    panelFind.href = playUrl({});
                    paintStart();
                }),
                panelFind,
            );
        }
        guestPanel(setupHost('friend'), t('friend.title'), boot.urls.play, t('hub.sign_in'));
        guestPanel(setupHost('computer'), t('hub.computer'), boot.urls.bot, t('hub.sign_in'));
    }

    paintStart();
    paintPanels();

    const top = data.top || [];
    const signIn = h(
        'section',
        {class: 'chess-card chess-card--row'},
        h('span', {class: 'chess-card__glyph'}, glyph('login')),
        h('div', {class: 'chess-card__grow'}, h('p', {class: 'chess-card__title'}, t('hub.guest_title')), h('p', {class: 'chess-card__meta'}, t('hub.guest_text'))),
        h('a', {class: 'chess-btn chess-btn--soft', href: boot.urls.play}, t('hub.sign_in')),
    );

    const topCard = h(
        'section',
        {class: 'chess-card'},
        h('div', {class: 'chess-card__row'}, h('h2', {class: 'chess-card__title'}, t('hub.top_title')), h('a', {class: 'chess-link', href: boot.urls.ratings}, t('hub.top_all'))),
        top.length === 0
            ? h('p', {class: 'chess-card__text'}, t('hub.top_empty'))
            : h('ol', {class: 'chess-top'}, ...top.map((row) => h('li', {}, h('span', {class: 'chess-top__rank'}, String(row.rank)), h('span', {class: 'chess-top__name'}, row.handle), h('strong', {class: 'chess-top__rating'}, String(row.rating))))),
    );

    mount.replaceChildren(
        h(
            'div',
            {class: 'chess-hub'},
            h('div', {class: 'chess-hub__main'}, heroSection(t('hub.hero_title'), t('hub.hero_text'), startBox), modeTiles(), signIn),
            h('aside', {class: 'chess-hub__side'}, topCard, arenaCard(data)),
        ),
        rulesBlock(),
    );
}

function mountMember() {
    const data = boot.data || {};
    const connection = getConnection(boot);
    createStatusBanner({t, boot, connection});

    const state = {
        control: initialControl(),
        you: boot.user,
        activeGameId: null,
        queue: null,
        searchingControl: null,
        room: null,
        players: [],
        count: 0,
        visible: readVisible(VISIBLE_KEY),
        query: '',
        results: null,
        outgoing: null,
        incoming: null,
        notice: null,
        roomControl: initialControl(),
        roomColor: 'random',
        codeDraft: cleanCode(params().get('code')),
        joining: false,
        connected: false,
        status: 'connecting',
        busy: false,
        pendingChallenge: params().get('challenge') || null,
    };
    let autoJoined = false;
    let noticeTimer = null;

    const incomingBox = h('div', {class: 'chess-incoming', 'aria-live': 'assertive'});
    const noticeBox = h('div', {class: 'chess-notice-box', 'aria-live': 'polite'});
    const startBox = h('div', {class: 'chess-start'});
    const modesBox = h('div', {class: 'chess-modes'});
    const lobbyBox = h('section', {class: 'chess-lobby'});
    const ratingBox = h('div', {});

    const currentClass = () => ratingClassOf(state.control, boot.controls);

    function showNotice(text, kind = 'info') {
        state.notice = {text, kind};
        clearTimeout(noticeTimer);
        noticeTimer = setTimeout(() => {
            state.notice = null;
            paintNotice();
        }, 8000);
        paintNotice();
    }

    function paintNotice() {
        noticeBox.replaceChildren();
        if (state.notice) {
            noticeBox.append(h('p', {class: `chess-notice chess-notice--${state.notice.kind}`}, glyph(state.notice.kind === 'error' ? 'warning' : 'info'), state.notice.text));
        }
    }

    function gameUrl(id) {
        return fillTemplate(boot.urls.game, id);
    }

    function selectControl(control) {
        state.control = control;
        if (!state.room && ROOM_CONTROLS.includes(control)) {
            state.roomControl = control;
        }
        writeStored(CONTROL_KEY, control);
        paintStart();
        paintLobby();
        paintRating();
    }

    async function startQueue() {
        state.busy = true;
        paintStart();
        const answer = await connection.emit('queue:join', {control: state.control});
        state.busy = false;
        if (answer.ok) {
            applyQueue(answer.data);
            state.searchingControl = state.control;
        } else {
            showNotice(refusalText(t, answer.code), 'error');
        }
        paintStart();
    }

    async function rejoinQueue(control) {
        const answer = await connection.emit('queue:join', {control});
        if (answer.ok) {
            applyQueue(answer.data);
        } else {
            state.searchingControl = null;
            showNotice(refusalText(t, answer.code), 'error');
        }
        paintStart();
    }

    async function cancelQueue() {
        state.searchingControl = null;
        const answer = await connection.emit('queue:leave', {});
        if (answer.ok) {
            state.queue = null;
        } else {
            showNotice(refusalText(t, answer.code), 'error');
        }
        paintStart();
    }

    function applyQueue(body) {
        if (!body || !body.control) {
            state.queue = null;
            return;
        }
        state.queue = {control: body.control, at: performance.now() - (Number(body.waitingMs) || 0), window: body.window || null};
    }

    function paintStart() {
        startBox.replaceChildren();
        if (state.activeGameId) {
            startBox.append(
                h('div', {class: 'chess-resume'}, h('div', {}, h('h2', {class: 'chess-resume__title'}, t('hub.resume_title')), h('p', {class: 'chess-resume__text'}, t('hub.resume_text'))), h('a', {class: 'chess-btn chess-btn--primary', href: gameUrl(state.activeGameId)}, glyph('play-circle'), t('hub.resume'))),
            );
        } else if (state.queue) {
            const waited = performance.now() - state.queue.at;
            const showBot = waited >= BOT_OFFER_MS;
            startBox.append(
                h(
                    'div',
                    {class: 'chess-searching', role: 'status'},
                    h('span', {class: 'chess-searching__time'}, formatClock(waited + 999)),
                    h('div', {class: 'chess-searching__text'}, h('p', {class: 'chess-searching__title'}, t('hub.searching_title')), h('p', {class: 'chess-searching__meta'}, `${state.queue.control}. ${queueWindowText(state.queue.window, t)}`)),
                    h('button', {type: 'button', class: 'chess-btn chess-btn--on-brand', onClick: cancelQueue}, t('hub.cancel')),
                ),
            );
            if (showBot) {
                startBox.append(h('div', {class: 'chess-offer'}, h('p', {}, t('hub.bot_offer')), h('a', {class: 'chess-btn', href: boot.urls.bot}, glyph('robot'), t('hub.practise'))));
            }
        } else {
            startBox.append(
                h('button', {type: 'button', class: 'chess-btn chess-btn--primary chess-btn--block chess-btn--tall', disabled: state.busy || !state.connected, onClick: startQueue}, glyph('search'), t('hub.find')),
            );
        }
        const busy = Boolean(state.activeGameId || state.queue);
        modesBox.replaceChildren(...modeButtons(busy));
        startBox.append(
            h(
                'div',
                {class: 'chess-start__more'},
                busy ? null : h('p', {class: 'chess-start__meta'}, t('hub.ready', {control: controlLabel(state.control)})),
                h('button', {type: 'button', class: 'chess-btn chess-btn--quiet chess-btn--compact', disabled: busy, onClick: () => openSetup('online')}, glyph('settings'), t('setup.open')),
            ),
        );
        paintOnline();
    }

    async function createRoom() {
        state.busy = true;
        paintFriend();
        const answer = await connection.emit('room:create', {control: state.roomControl, color: state.roomColor});
        state.busy = false;
        if (answer.ok) {
            applyRoom(answer.data);
        } else {
            showNotice(refusalText(t, answer.code), 'error');
        }
        paintFriend();
    }

    function applyRoom(body) {
        if (!body || !body.code) {
            state.room = null;
            return;
        }
        state.room = {code: body.code, control: body.control, color: body.color, at: performance.now(), remainingMs: Number(body.remainingMs) || 0};
        state.roomControl = body.control;
        if (CLOCK_CARD_CONTROLS.includes(body.control) && state.control !== body.control) {
            state.control = body.control;
            writeStored(CONTROL_KEY, body.control);
            paintStart();
            paintLobby();
            paintRating();
        }
    }

    async function cancelRoom() {
        await connection.emit('room:cancel', {});
        state.room = null;
        paintFriend();
    }

    async function joinRoom() {
        if (!validCode(state.codeDraft)) {
            showNotice(t('friend.code_invalid'), 'error');
            return;
        }
        state.joining = true;
        paintFriend();
        const answer = await connection.emit('room:join', {code: state.codeDraft});
        state.joining = false;
        if (!answer.ok) {
            showNotice(answer.code === 'not_found' || answer.code === 'unavailable' ? t('friend.code_unknown') : refusalText(t, answer.code), 'error');
        }
        paintFriend();
    }

    async function drawQr(canvas, link) {
        try {
            const module = await import('qrcode');
            const QRCode = module.default || module;
            await QRCode.toCanvas(canvas, link, {width: 176, margin: 1, color: {dark: '#0f172a', light: '#ffffff'}});
        } catch (error) {
            canvas.remove();
        }
    }

    function paintFriend() {
        const friendBox = setupHost('friend');
        if (!friendBox) {
            return;
        }
        const focusId = document.activeElement && document.activeElement.id;
        friendBox.replaceChildren();
        friendBox.append(h('h3', {class: 'chess-setup__title'}, t('friend.title')));

        if (state.room) {
            const link = `${window.location.origin}${boot.urls.play}?${new URLSearchParams({code: state.room.code}).toString()}`;
            const canvas = h('canvas', {class: 'chess-friend__qr', width: '176', height: '176', role: 'img', 'aria-label': t('friend.qr_label')});
            const linkInput = h('input', {class: 'chess-input', type: 'text', readonly: true, value: link, id: 'chess-friend-link', 'aria-label': t('friend.link')});
            const copy = h('button', {type: 'button', class: 'chess-btn', onClick: async () => {
                try {
                    await navigator.clipboard.writeText(link);
                    copy.lastChild.textContent = t('friend.copied');
                } catch (error) {
                    linkInput.select();
                }
            }}, glyph('copy'), t('friend.copy'));
            const left = Math.max(0, remainingFrom(state.room.remainingMs, state.room.at, performance.now()));
            friendBox.append(
                h(
                    'div',
                    {class: 'chess-room'},
                    h('div', {class: 'chess-room__main'}, h('p', {class: 'chess-room__label'}, t('friend.code_label', {control: controlLabel(state.room.control)})), h('p', {class: 'chess-room__code', 'aria-label': state.room.code.split('').join(' ')}, state.room.code), h('p', {class: 'chess-room__wait', role: 'status'}, t('friend.waiting', {time: formatClock(left)}))),
                    canvas,
                ),
                h('div', {class: 'chess-room__link'}, linkInput, copy),
                h('button', {type: 'button', class: 'chess-btn', onClick: cancelRoom}, glyph('x'), t('friend.cancel')),
            );
            drawQr(canvas, link);
        } else {
            const controlGroup = h('div', {class: 'chess-choices chess-choices--wrap', role: 'radiogroup', 'aria-label': t('friend.clock')});
            ROOM_CONTROLS.forEach((control) => {
                const input = h('input', {type: 'radio', name: 'chess-room-control', value: control, class: 'chess-choice__input', checked: state.roomControl === control});
                input.addEventListener('change', () => {
                    state.roomControl = control;
                });
                controlGroup.append(h('label', {class: 'chess-choice'}, input, h('span', {class: 'chess-choice__face'}, controlLabel(control))));
            });
            const colorGroup = h('div', {class: 'chess-choices', role: 'radiogroup', 'aria-label': t('friend.colour')});
            COLORS.forEach((color) => {
                const input = h('input', {type: 'radio', name: 'chess-room-color', value: color, class: 'chess-choice__input', checked: state.roomColor === color});
                input.addEventListener('change', () => {
                    state.roomColor = color;
                });
                const mark = color === 'random' ? glyph('shuffle') : pieceUse(color === 'white' ? 'wk' : 'bk');
                colorGroup.append(h('label', {class: 'chess-choice'}, input, h('span', {class: 'chess-choice__face'}, mark, t(`friend.colour_${color}`))));
            });
            friendBox.append(
                h('p', {class: 'chess-field-label'}, t('friend.clock')),
                controlGroup,
                h('p', {class: 'chess-field-label'}, t('friend.colour')),
                colorGroup,
                h('button', {type: 'button', class: 'chess-btn chess-btn--soft', disabled: state.busy || !state.connected, onClick: createRoom, 'data-chess-setup-focus': 'friend'}, glyph('plus'), t('friend.create')),
            );
        }

        const codeInput = h('input', {class: 'chess-input chess-input--code', id: 'chess-code-input', type: 'text', inputmode: 'numeric', autocomplete: 'off', maxlength: '6', pattern: '[0-9]{6}', value: state.codeDraft, placeholder: '000000', 'aria-label': t('friend.enter_label')});
        codeInput.addEventListener('input', () => {
            state.codeDraft = cleanCode(codeInput.value);
            codeInput.value = state.codeDraft;
        });
        codeInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                joinRoom();
            }
        });
        friendBox.append(
            h('div', {class: 'chess-join'}, h('p', {class: 'chess-field-label'}, t('friend.enter')), h('div', {class: 'chess-join__row'}, codeInput, h('button', {type: 'button', class: 'chess-btn', disabled: state.joining || !state.connected, onClick: joinRoom}, t('friend.join')))),
        );
        if (focusId) {
            const again = document.getElementById(focusId);
            if (again) {
                again.focus();
            }
        }
    }

    async function sendChallenge(pid, handle) {
        if (state.outgoing) {
            return;
        }
        const answer = await connection.emit('challenge:send', {pid, control: state.control, color: 'random'});
        if (!answer.ok) {
            showNotice(answer.code === 'unavailable' ? t('lobby.unavailable', {handle: handle || ''}) : refusalText(t, answer.code), 'error');
            return;
        }
        state.outgoing = {id: answer.data.id, handle, at: performance.now(), remainingMs: Number(answer.data.remainingMs) || 30000};
        paintIncoming();
        paintLobby();
    }

    async function cancelChallenge() {
        if (!state.outgoing) {
            return;
        }
        const id = state.outgoing.id;
        state.outgoing = null;
        paintIncoming();
        paintLobby();
        await connection.emit('challenge:cancel', {id});
    }

    async function respond(accept) {
        const incoming = state.incoming;
        if (!incoming) {
            return;
        }
        state.incoming = null;
        paintIncoming();
        const answer = await connection.emit('challenge:respond', {id: incoming.id, accept});
        if (!answer.ok) {
            showNotice(answer.code === 'unavailable' || answer.code === 'not_found' ? t('challenge.gone') : refusalText(t, answer.code), 'error');
        }
    }

    function paintIncoming() {
        incomingBox.replaceChildren();
        if (state.incoming) {
            const left = remainingFrom(state.incoming.remainingMs, state.incoming.at, performance.now());
            const colorText = state.incoming.color === 'random' ? t('challenge.colour_random') : t(`challenge.colour_${state.incoming.color}`);
            incomingBox.append(
                h(
                    'div',
                    {class: 'chess-incoming__card', role: 'alertdialog', 'aria-label': t('challenge.incoming_title', {handle: state.incoming.from.handle})},
                    avatar(state.incoming.from.handle, false),
                    h('div', {class: 'chess-incoming__text'}, h('p', {class: 'chess-incoming__title'}, t('challenge.incoming_title', {handle: state.incoming.from.handle})), h('p', {class: 'chess-incoming__meta', 'data-left': 'in', 'data-template': t('challenge.incoming_meta', {control: controlLabel(state.incoming.control), colour: colorText, time: '{time}'})}, t('challenge.incoming_meta', {control: controlLabel(state.incoming.control), colour: colorText, time: formatClock(left)}))),
                    h('div', {class: 'chess-incoming__buttons'}, h('button', {type: 'button', class: 'chess-btn chess-btn--primary', onClick: () => respond(true)}, glyph('check'), t('challenge.accept')), h('button', {type: 'button', class: 'chess-btn', onClick: () => respond(false)}, glyph('x'), t('challenge.decline'))),
                ),
            );
        }
        if (state.outgoing) {
            const left = remainingFrom(state.outgoing.remainingMs, state.outgoing.at, performance.now());
            incomingBox.append(
                h(
                    'div',
                    {class: 'chess-incoming__card chess-incoming__card--sent', role: 'status'},
                    avatar(state.outgoing.handle, false),
                    h('div', {class: 'chess-incoming__text'}, h('p', {class: 'chess-incoming__title'}, t('challenge.sent_title', {handle: state.outgoing.handle})), h('p', {class: 'chess-incoming__meta', 'data-left': 'out', 'data-template': t('challenge.sent_meta', {time: '{time}'})}, t('challenge.sent_meta', {time: formatClock(left)}))),
                    h('button', {type: 'button', class: 'chess-btn', onClick: cancelChallenge}, t('challenge.cancel')),
                ),
            );
        }
    }

    function listPlayers() {
        const source = state.results === null ? state.players : state.results;
        return source.filter((player) => player.pid !== state.you.pid);
    }

    function playerRow(player) {
        const entry = readRating(player.ratings, currentClass());
        const busy = player.status === 'playing';
        const league = entry.provisional ? t('lobby.calibrating') : leagueName(t, leagueFor(entry.rating, boot.leagues));
        let action;
        if (busy) {
            action = h('span', {class: 'chess-row__busy'}, t('lobby.playing'));
        } else {
            action = h('button', {type: 'button', class: 'chess-btn chess-btn--quiet chess-btn--compact', disabled: Boolean(state.outgoing || state.activeGameId || state.queue || !state.connected), onClick: () => sendChallenge(player.pid, player.handle), 'aria-label': t('lobby.challenge_aria', {handle: player.handle})}, t('lobby.challenge'));
        }
        return h('li', {class: 'chess-row'}, avatar(player.handle, false), h('span', {class: 'chess-row__name'}, player.handle), h('span', {class: 'chess-row__league'}, league), h('strong', {class: 'chess-row__rating'}, ratingText(entry)), action);
    }

    let searchSeq = 0;
    let searchTimer = null;

    function onSearchInput(value) {
        state.query = value;
        clearTimeout(searchTimer);
        if (value.trim().length < 2) {
            state.results = null;
            paintList();
            return;
        }
        searchTimer = setTimeout(async () => {
            const seq = ++searchSeq;
            const answer = await connection.emit('lobby:search', {q: value.trim()});
            if (seq !== searchSeq) {
                return;
            }
            state.results = answer.ok ? answer.data.players || [] : [];
            if (!answer.ok) {
                showNotice(refusalText(t, answer.code), 'error');
            }
            paintList();
        }, 300);
    }

    const listHost = h('div', {class: 'chess-lobby__list'});
    const search = h('input', {type: 'search', class: 'chess-input chess-input--search', id: 'chess-lobby-search', placeholder: t('lobby.search_placeholder'), 'aria-label': t('lobby.search_label'), maxlength: '32', autocomplete: 'off'});
    search.addEventListener('input', () => onSearchInput(search.value));
    const visibleInput = h('input', {type: 'checkbox', class: 'chess-switch__input', checked: state.visible, id: 'chess-visible'});
    visibleInput.addEventListener('change', async () => {
        state.visible = visibleInput.checked;
        writeStored(VISIBLE_KEY, state.visible ? '1' : '0');
        await connection.emit('lobby:visibility', {visible: state.visible});
        paintList();
    });

    const countChip = h('span', {class: 'chess-lobby__count', role: 'status', hidden: true});

    lobbyBox.append(
        h('div', {class: 'chess-lobby__head'}, h('div', {class: 'chess-lobby__heading'}, h('h2', {class: 'chess-section-title'}, t('lobby.title')), countChip), h('div', {class: 'chess-search'}, glyph('search'), search)),
        h('label', {class: 'chess-switch chess-switch--inline'}, h('span', {class: 'chess-switch__copy'}, h('span', {class: 'chess-switch__name'}, t('lobby.visible')), h('span', {class: 'chess-switch__text'}, t('lobby.visible_text'))), visibleInput),
        listHost,
    );

    function paintList() {
        listHost.replaceChildren();
        const rows = listPlayers();
        const online = state.results === null ? state.count : null;
        countChip.hidden = online === null || online === 0;
        countChip.textContent = online === null ? '' : t('lobby.count', {count: online});
        if (!state.connected && state.players.length === 0) {
            listHost.append(emptyState('hourglass', t(`conn.${state.status}`)));
            return;
        }
        if (state.results !== null && rows.length === 0) {
            listHost.append(emptyState('search', t('lobby.no_results', {query: state.query.trim()})));
            return;
        }
        if (rows.length === 0) {
            listHost.append(emptyState('users', t('lobby.empty_title'), t(state.visible ? 'lobby.empty_text' : 'lobby.empty_hidden')));
            return;
        }
        listHost.append(h('ul', {class: 'chess-rows'}, ...rows.map(playerRow)));
    }

    function paintLobby() {
        paintList();
    }

    function paintOnline() {
        const host = setupHost('online');
        if (!host) {
            return;
        }
        host.replaceChildren(
            h('h3', {class: 'chess-setup__title'}, t('hub.pick_time')),
            controlCards(state, selectControl),
            h('p', {class: 'chess-setup__text'}, t('setup.online_text')),
            h('button', {type: 'button', class: 'chess-btn chess-btn--primary chess-btn--block', disabled: state.busy || !state.connected, onClick: () => {
                closeSetup();
                startQueue();
            }, 'data-chess-setup-focus': 'online'}, glyph('search'), t('hub.find')),
        );
    }

    function paintRating() {
        const ratingClass = currentClass();
        const entry = readRating(state.you.ratings, ratingClass);
        const rating = entry.rating === null ? 1000 : entry.rating;
        const leagueKey = leagueFor(rating, boot.leagues);
        const next = nextLeague(rating, boot.leagues);
        let progress;
        let line;
        let right = '';
        if (entry.provisional) {
            progress = entry.games / 10;
            line = t('rating.calibration', {n: entry.games, total: 10});
            right = t('rating.calibration_hint');
        } else {
            progress = leagueProgress(rating, boot.leagues);
            line = next ? t('rating.to_next', {points: next.remaining, league: leagueName(t, next.key)}) : t('rating.top');
            right = next ? String(next.to) : '';
        }
        ratingBox.replaceChildren(
            h(
                'section',
                {class: 'chess-card'},
                h(
                    'div',
                    {class: 'chess-me'},
                    avatar(state.you.handle, true),
                    h('div', {class: 'chess-me__text'}, h('p', {class: 'chess-me__name'}, state.you.handle), h('p', {class: 'chess-me__league'}, entry.provisional ? t('rating.provisional') : leagueName(t, leagueKey))),
                    h('strong', {class: 'chess-me__rating', 'aria-label': t('rating.aria', {rating: ratingText(entry), class: t(`rating.class_${ratingClass}`)})}, ratingText(entry) || '1000?'),
                ),
                h('div', {class: 'chess-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.round(progress * 100)), 'aria-label': line}, h('span', {class: 'chess-bar__fill', style: `width:${Math.round(progress * 100)}%`})),
                h('div', {class: 'chess-bar__legend'}, h('span', {}, entry.provisional ? '0' : String(next ? next.from : '')), h('span', {class: 'chess-bar__line'}, line), h('span', {}, entry.provisional ? '10' : right)),
                h('p', {class: 'chess-card__meta'}, t(`rating.class_${ratingClass}_note`)),
            ),
        );
    }

    function applyLobby(body) {
        state.players = (body && body.players) || [];
        state.count = (body && body.count) || state.players.length;
        paintList();
    }

    function onSession(body) {
        state.connected = true;
        state.you = body.you ? {...state.you, ...body.you, ratings: body.you.ratings || state.you.ratings} : state.you;
        state.activeGameId = body.activeGameId || null;
        const lostQueue = !body.queue && !body.activeGameId && state.searchingControl;
        applyQueue(body.queue);
        if (body.queue || body.activeGameId) {
            state.searchingControl = body.queue ? body.queue.control : null;
        }
        applyRoom(body.room);
        paintStart();
        paintFriend();
        paintRating();
        paintList();
        if (lostQueue) {
            rejoinQueue(lostQueue);
        }
        connection.emit('lobby:enter', {visible: state.visible}).then((answer) => {
            if (answer.ok) {
                applyLobby(answer.data);
            }
        });
        if (state.pendingChallenge && !state.activeGameId) {
            const pid = state.pendingChallenge;
            state.pendingChallenge = null;
            window.history.replaceState(null, '', boot.urls.hub);
            sendChallenge(pid, '');
        }
        if (!autoJoined && validCode(state.codeDraft) && !state.activeGameId) {
            autoJoined = true;
            joinRoom();
        }
    }

    connection.on('session:state', onSession);
    connection.on('lobby:state', applyLobby);
    connection.on('queue:state', (body) => {
        applyQueue(body);
        if (!body || !body.control) {
            state.searchingControl = null;
        }
        paintStart();
    });
    connection.on('room:state', (body) => {
        applyRoom(body);
        paintFriend();
    });
    connection.on('challenge:incoming', (body) => {
        state.incoming = {...body, at: performance.now()};
        paintIncoming();
    });
    connection.on('challenge:closed', (body) => {
        if (state.outgoing && state.outgoing.id === body.id) {
            const handle = state.outgoing.handle;
            state.outgoing = null;
            paintIncoming();
            paintLobby();
            if (body.why !== 'accepted' && body.why !== 'cancelled') {
                showNotice(t(`challenge.closed_${body.why}`, {handle}), 'info');
            }
        }
        if (state.incoming && state.incoming.id === body.id) {
            const handle = state.incoming.from.handle;
            state.incoming = null;
            paintIncoming();
            if (body.why === 'expired' || body.why === 'cancelled') {
                showNotice(t(`challenge.incoming_${body.why}`, {handle}), 'info');
            }
        }
    });
    connection.on('game:start', (body) => {
        window.location.assign(gameUrl(body.id));
    });
    connection.onStatus((status) => {
        state.connected = status === 'connected';
        state.status = status;
        paintStart();
        paintFriend();
        paintList();
    });

    window.setInterval(() => {
        if (state.queue) {
            const waited = performance.now() - state.queue.at;
            const time = startBox.querySelector('.chess-searching__time');
            if (time) {
                time.textContent = formatClock(waited + 999);
            }
            if (waited >= BOT_OFFER_MS && !startBox.querySelector('.chess-offer')) {
                paintStart();
            }
        }
        if (state.room) {
            const host = setupHost('friend');
            const wait = host && host.querySelector('.chess-room__wait');
            if (wait) {
                wait.textContent = t('friend.waiting', {time: formatClock(remainingFrom(state.room.remainingMs, state.room.at, performance.now()))});
            }
        }
        if (state.incoming || state.outgoing) {
            const now = performance.now();
            if (state.incoming && remainingFrom(state.incoming.remainingMs, state.incoming.at, now) <= 0) {
                state.incoming = null;
            }
            if (state.outgoing && remainingFrom(state.outgoing.remainingMs, state.outgoing.at, now) <= 0) {
                state.outgoing = null;
                paintLobby();
            }
            incomingBox.querySelectorAll('[data-left]').forEach((node) => {
                const source = node.dataset.left === 'in' ? state.incoming : state.outgoing;
                if (source) {
                    node.textContent = node.dataset.template.replace('{time}', formatClock(remainingFrom(source.remainingMs, source.at, now)));
                }
            });
            if (!state.incoming && incomingBox.querySelector('[data-left="in"]')) {
                paintIncoming();
            }
        }
    }, 1000);

    paintStart();
    paintFriend();
    paintRating();
    paintList();
    paintIncoming();
    const computerHost = setupHost('computer');
    if (computerHost) {
        createBotSetup({host: computerHost, t: learning, boot});
    }

    const left = h('div', {class: 'chess-hub__main'}, incomingBox, noticeBox, heroSection(t('hub.hero_title'), t('hub.hero_text'), startBox), modesBox, lobbyBox);
    const side = h('aside', {class: 'chess-hub__side'}, ratingBox, lessonCard(data), arenaCard(data));
    mount.replaceChildren(h('div', {class: 'chess-hub'}, left, side), rulesBlock());
}

if (mount) {
    if (boot.user && boot.socket) {
        mountMember();
    } else {
        mountGuest();
    }
    trackSetup(addressedTab() || (validCode(cleanCode(params().get('code'))) ? 'friend' : null));
    revealActiveTab();
}

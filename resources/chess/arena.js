import './base.css';
import './online.css';
import {bootData, fillTemplate, h, revealActiveTab} from './dom.js';
import {getConnection} from './socket.js';
import {avatar, createStatusBanner, emptyState, glyph, onlineTranslator, refusalText} from './online-kit.js';
import {formatClock, pinnedRow, remainingFrom, resultBadge} from './online-logic.js';

const boot = bootData();
const t = onlineTranslator();
const VISIBLE_ROWS = 20;
const mount = document.querySelector('[data-chess-page="arena"]');

const WATCH_RETRY_MS = 3000;
const WATCH_RETRY_LIMIT_MS = 45000;

function mountArena() {
    const info = boot.data.arena;
    const connection = getConnection(boot);
    createStatusBanner({t, boot, connection});

    const state = {
        title: info.title,
        control: info.control,
        status: info.status,
        startsAt: performance.now() + (info.startsAt - Date.now()),
        endsAt: performance.now() + (info.endsAt - Date.now()),
        joined: false,
        paused: false,
        searching: false,
        rows: boot.data.rows || [],
        players: info.players,
        activeGameId: null,
        notice: null,
        quiet: false,
        busy: false,
        live: false,
    };

    const head = h('div', {class: 'chess-arena__head'});
    const tableHost = h('div', {class: 'chess-arena__table'});
    const sideHost = h('div', {class: 'chess-arena__side'});

    function timerLabel() {
        const now = performance.now();
        if (state.status === 'upcoming') {
            return {label: t('arena.starts_in'), value: formatClock(Math.max(0, state.startsAt - now))};
        }
        if (state.status === 'running') {
            return {label: t('arena.ends_in'), value: formatClock(Math.max(0, state.endsAt - now))};
        }
        return {label: t(`arena.status_${state.status}`), value: ''};
    }

    function paintHead() {
        const timer = timerLabel();
        head.replaceChildren(
            h('div', {}, h('h2', {class: 'chess-arena__title'}, state.title), h('p', {class: 'chess-arena__meta'}, t('arena.meta', {control: state.control, count: state.rows.length || state.players}))),
            h('div', {class: 'chess-arena__timer'}, h('span', {class: 'chess-arena__timer-label'}, timer.label), timer.value ? h('span', {class: 'chess-arena__timer-value', role: 'timer'}, timer.value) : null),
        );
    }

    function badge(value) {
        const entry = resultBadge(value);
        const label = t(`history.outcome_${entry.kind}`);
        return h('span', {class: `chess-badge chess-badge--${entry.kind}`, title: label, 'aria-label': label, role: 'img'}, entry.text);
    }

    function rowNode(row, mine) {
        return h(
            'tr',
            {class: mine ? 'chess-arena__row chess-arena__row--me' : 'chess-arena__row'},
            h('td', {class: 'chess-arena__rank'}, String(row.rank)),
            h('td', {}, h('div', {class: 'chess-arena__player'}, avatar(row.handle, mine), h('div', {class: 'chess-arena__who'}, h('span', {class: 'chess-arena__name'}, mine ? t('arena.you', {handle: row.handle}) : row.handle), h('span', {class: 'chess-arena__sub'}, t('arena.wdl', {w: row.wins, d: row.draws, l: row.losses}))))),
            h('td', {class: 'chess-arena__last'}, h('div', {class: 'chess-badges'}, ...row.last.map(badge))),
            h('td', {class: 'chess-arena__games'}, String(row.games)),
            h('td', {class: 'chess-arena__points'}, h('strong', {}, String(row.points)), row.streak >= 2 ? h('span', {class: 'chess-streak', title: t('arena.streak')}, glyph('fire')) : null),
        );
    }

    function paintTable() {
        const rows = state.rows;
        if (rows.length === 0) {
            tableHost.replaceChildren(emptyState('trophy', t(state.status === 'upcoming' ? 'arena.empty_upcoming' : 'arena.empty')));
            return;
        }
        const mePid = boot.user ? boot.user.pid : null;
        const body = h('tbody', {}, ...rows.slice(0, VISIBLE_ROWS).map((row) => rowNode(row, row.pid === mePid)));
        const pinned = pinnedRow(rows, mePid, VISIBLE_ROWS);
        if (pinned) {
            body.append(h('tr', {class: 'chess-arena__gap', 'aria-hidden': 'true'}, h('td', {colspan: '5'}, '…')), rowNode(pinned, true));
        }
        tableHost.replaceChildren(h(
            'table',
            {class: 'chess-table'},
            h('caption', {class: 'chess-sr'}, t('arena.standings')),
            h('thead', {}, h('tr', {}, h('th', {scope: 'col'}, t('arena.col_rank')), h('th', {scope: 'col'}, t('arena.col_player')), h('th', {scope: 'col', class: 'chess-arena__last'}, t('arena.col_last')), h('th', {scope: 'col', class: 'chess-arena__games'}, t('arena.col_games')), h('th', {scope: 'col'}, t('arena.col_points')))),
            body,
        ));
    }

    async function join() {
        state.busy = true;
        paintSide();
        const answer = await connection.emit('arena:join', {id: info.id});
        state.busy = false;
        state.notice = answer.ok ? null : answer.code === 'not_allowed' ? t('arena.join_early') : refusalText(t, answer.code);
        if (answer.ok) {
            state.joined = true;
            state.paused = false;
        }
        paintSide();
    }

    async function pause() {
        state.busy = true;
        paintSide();
        const answer = await connection.emit('arena:pause', {id: info.id});
        state.busy = false;
        state.notice = answer.ok ? null : refusalText(t, answer.code);
        if (answer.ok) {
            state.paused = true;
            state.searching = false;
        }
        paintSide();
    }

    function statusCard() {
        const card = h('div', {class: 'chess-arena__action'});
        if (state.activeGameId) {
            card.append(h('h3', {class: 'chess-arena__action-title'}, t('arena.playing_title')), h('p', {class: 'chess-arena__action-text'}, t('arena.playing_text')), h('a', {class: 'chess-btn chess-btn--on-brand', href: fillTemplate(boot.urls.game, state.activeGameId)}, glyph('play-circle'), t('arena.resume')));
            return card;
        }
        if (state.status === 'finished' || state.status === 'cancelled') {
            card.classList.add('chess-arena__action--plain');
            card.append(h('h3', {class: 'chess-arena__action-title'}, t(`arena.status_${state.status}`)), h('p', {class: 'chess-arena__action-text'}, t(`arena.status_${state.status}_text`)));
            return card;
        }
        if (!state.joined) {
            card.append(h('h3', {class: 'chess-arena__action-title'}, t(state.status === 'upcoming' ? 'arena.join_title_upcoming' : 'arena.join_title')), h('p', {class: 'chess-arena__action-text'}, t('arena.join_text')), h('button', {type: 'button', class: 'chess-btn chess-btn--on-brand', disabled: state.busy || !state.live, onClick: join}, glyph('play-circle'), t('arena.join')));
        } else if (state.paused) {
            card.classList.add('chess-arena__action--plain');
            card.append(h('h3', {class: 'chess-arena__action-title'}, t('arena.paused_title')), h('p', {class: 'chess-arena__action-text'}, t('arena.paused_text')), h('button', {type: 'button', class: 'chess-btn chess-btn--primary', disabled: state.busy || !state.live, onClick: join}, glyph('play-circle'), t('arena.resume_play')));
        } else if (state.status === 'upcoming') {
            card.append(h('h3', {class: 'chess-arena__action-title'}, t('arena.waiting_title')), h('p', {class: 'chess-arena__action-text'}, t('arena.waiting_text')), h('button', {type: 'button', class: 'chess-btn chess-btn--on-brand', disabled: state.busy || !state.live, onClick: pause}, glyph('pause'), t('arena.pause')));
        } else {
            card.append(h('h3', {class: 'chess-arena__action-title'}, t('arena.searching_title')), h('p', {class: 'chess-arena__action-text', role: 'status'}, t('arena.searching_text')), h('button', {type: 'button', class: 'chess-btn chess-btn--on-brand', disabled: state.busy || !state.live, onClick: pause}, glyph('pause'), t('arena.pause')));
        }
        return card;
    }

    function paintSide() {
        sideHost.replaceChildren(...[
            statusCard(),
            state.notice ? h('p', {class: state.quiet ? 'chess-notice' : 'chess-notice chess-notice--error', role: state.quiet ? 'status' : 'alert'}, glyph(state.quiet ? 'hourglass' : 'warning'), state.notice) : null,
            h(
                'section',
                {class: 'chess-points'},
                h('h3', {class: 'chess-points__title'}, t('arena.points_title')),
                h('dl', {class: 'chess-points__list'}, ...['win', 'draw', 'loss', 'streak'].flatMap((key) => [h('dt', {}, t(`arena.points_${key}`)), h('dd', {}, t(`arena.points_${key}_value`))])),
            ),
        ].filter(Boolean));
    }

    function applyArena(body) {
        if (body.id !== info.id) {
            return;
        }
        state.live = true;
        state.title = body.title || state.title;
        state.control = body.control || state.control;
        state.status = body.status;
        state.startsAt = performance.now() + Number(body.startsInMs || 0);
        state.endsAt = performance.now() + Number(body.endsInMs || 0);
        state.joined = Boolean(body.joined);
        state.paused = Boolean(body.paused);
        state.searching = Boolean(body.searching);
        state.rows = body.rows || state.rows;
        paintHead();
        paintTable();
        paintSide();
    }

    let watchRun = 0;

    async function watchArena() {
        watchRun += 1;
        const run = watchRun;
        const startedAt = performance.now();
        let answer = await connection.emit('arena:watch', {id: info.id});
        while (!answer.ok && answer.code === 'not_found' && run === watchRun && performance.now() - startedAt < WATCH_RETRY_LIMIT_MS) {
            state.notice = t('arena.preparing');
            state.quiet = true;
            paintSide();
            await new Promise((resolve) => {
                window.setTimeout(resolve, WATCH_RETRY_MS);
            });
            if (run !== watchRun) {
                return;
            }
            answer = await connection.emit('arena:watch', {id: info.id});
        }
        if (run !== watchRun) {
            return;
        }
        state.quiet = false;
        if (answer.ok) {
            state.notice = null;
            applyArena({id: info.id, ...answer.data});
        } else {
            state.notice = refusalText(t, answer.code);
            paintSide();
        }
    }

    connection.on('session:state', (body) => {
        state.live = true;
        state.activeGameId = body.activeGameId || null;
        watchArena();
    });
    connection.on('arena:state', applyArena);
    connection.on('game:start', (body) => {
        window.location.assign(fillTemplate(boot.urls.game, body.id));
    });
    connection.onStatus((status) => {
        state.live = status === 'connected';
        paintSide();
    });
    window.addEventListener('pagehide', () => {
        connection.emit('arena:unwatch', {id: info.id}, 500);
    });

    window.setInterval(() => {
        const timer = head.querySelector('.chess-arena__timer-value');
        if (timer) {
            timer.textContent = timerLabel().value;
        }
    }, 1000);

    paintHead();
    paintTable();
    paintSide();
    mount.replaceChildren(head, h('div', {class: 'chess-arena'}, tableHost, sideHost));
}

if (mount) {
    mountArena();
    revealActiveTab();
}

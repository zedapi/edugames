import { measureRoom, panelLayout, playersFit } from './panels.js';

const DANGER_MS = 3000;

function make(tag, className = '', text = '') {
    const node = document.createElement(tag);
    node.className = className;
    if (text !== '') node.textContent = text;

    return node;
}

function hide(node) {
    node.setAttribute('aria-hidden', 'true');

    return node;
}

function seatOf(panel) {
    const seat = hide(make('span', 'match-seat', String(panel.id + 1)));
    seat.dataset.seat = String(panel.id);

    return seat;
}

function valued(className, label, icon = null) {
    const node = make('span', className);
    const value = make('span');
    if (icon) node.append(icon);
    node.append(make('span', 'sr-only', `${label} `), value);

    return { node, value };
}

function formatClock(totalSeconds) {
    const seconds = Math.max(0, totalSeconds);

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

function createScores(panels, i18n) {
    const values = new Map();
    const items = panels.map((panel) => {
        const item = make('li', 'match-score');
        const value = make('strong', 'match-score__value', '0');
        item.append(seatOf(panel), make('span', 'match-score__name', panel.name), make('span', 'sr-only', ` ${i18n.mpScore} `), value);
        values.set(panel.id, value);

        return item;
    });

    return { items, values };
}

function createStrip(panels, i18n, title) {
    const node = make('div', 'match-strip');
    node.setAttribute('role', 'group');
    node.setAttribute('aria-label', title);
    const clock = valued('match-strip__clock', i18n.mpTimeLeft);
    const scores = createScores(panels, i18n);
    const list = make('ul', 'match-scores');
    list.append(...scores.items);
    const heading = make('p', 'match-strip__title', title);
    const names = scores.items.map((item) => item.children[1]);
    const cut = (part) => part.scrollWidth > part.clientWidth;
    node.append(clock.node, heading, list);

    return {
        node,
        clock: clock.value,
        values: scores.values,
        fit() {
            node.toggleAttribute('data-tight', false);
            node.toggleAttribute('data-tight', [heading, ...names].some(cut) || heading.offsetHeight > node.clientHeight);
        },
    };
}

function createPanel(panel, { i18n, icon, boardClass, noteInHead, ready }) {
    const section = make('section', 'match-panel');
    section.setAttribute('aria-label', panel.name);
    section.setAttribute('tabindex', '-1');
    section.dataset.seat = String(panel.id);

    const head = make('header', 'match-panel__head');
    const name = make('h2', 'match-panel__name', panel.name);
    name.id = `match-name-${panel.id}`;
    const level = valued('match-panel__stat', i18n.mpLevel, icon('level'));
    const score = valued('match-panel__stat match-panel__stat--score', i18n.mpScore, icon('score'));
    const stats = make('p', 'match-panel__stats');
    stats.append(level.node, score.node);
    const id = make('div', 'match-panel__id');
    id.append(name, stats);
    const time = valued('match-panel__time', i18n.mpPlayerTime);
    const bar = hide(make('span', 'match-panel__bar'));
    const fill = make('span', 'match-panel__fill');
    bar.append(fill);
    head.append(seatOf(panel), id, time.node);

    const field = make('div', 'match-panel__field');
    const board = make('div', `match-board ${boardClass}`);
    board.dataset.panel = String(panel.id);
    board.setAttribute('role', 'group');
    board.setAttribute('aria-labelledby', name.id);
    field.append(board);

    const note = hide(make('span', 'match-panel__note'));
    note.hidden = true;
    (noteInHead ? head : field).append(note);

    const live = make('span', 'sr-only');
    live.setAttribute('role', 'status');

    let button = null;

    if (ready) {
        button = make('button', 'match-panel__ready');
        button.type = 'button';
        button.dataset.panel = String(panel.id);
        button.hidden = true;
        const label = make('span', 'match-panel__ready-label', ready);
        label.id = `match-ready-${panel.id}`;
        button.setAttribute('aria-labelledby', `${label.id} ${name.id}`);
        const tick = icon('check');
        if (tick) button.append(tick);
        button.append(label);
        head.append(button);
    }

    section.append(head, bar, field, live);

    let shown = -1;

    return {
        section,
        board,
        ready: button,
        showStats() {
            level.value.textContent = String(panel.level);
            score.value.textContent = String(panel.score);
        },
        showTime(leftMs, totalMs) {
            const left = Math.max(0, leftMs);
            const seconds = Math.ceil(left / 1000);
            fill.style.width = `${Math.min(100, (left / totalMs) * 100)}%`;

            if (seconds !== shown) {
                shown = seconds;
                time.value.textContent = String(seconds);
                section.toggleAttribute('data-danger', left <= DANGER_MS);
            }
        },
        showNote(kind = null, text = '') {
            note.replaceChildren();
            note.hidden = kind === null;
            if (kind === null) return;
            note.dataset.kind = kind;
            const mark = icon(kind);
            if (mark) note.append(mark);
            note.append(make('span', '', text));
        },
        say(text) {
            live.textContent = text;
        },
    };
}

export function createMatchStage({ stage, clockPill, topScores, panels, game, boardClass, noteInHead = false, ready = '', i18n, title, icon }) {
    const topClock = clockPill?.querySelector('strong') ?? null;
    const strip = createStrip(panels, i18n, title);
    const top = createScores(panels, i18n);
    const grid = make('div', 'match-grid');
    const views = new Map(panels.map((panel) => [panel.id, createPanel(panel, { i18n, icon, boardClass, noteInHead, ready })]));
    const wait = make('div', 'match-wait');
    wait.setAttribute('role', 'alert');
    wait.hidden = true;

    grid.append(...panels.map((panel) => views.get(panel.id).section));
    stage.dataset.match = game;
    stage.replaceChildren(strip.node, grid, wait);
    topScores?.replaceChildren(...top.items);

    let room = null;

    return {
        views,
        showClock(seconds) {
            const text = formatClock(seconds);
            strip.clock.textContent = text;
            if (topClock) topClock.textContent = text;
            const danger = seconds * 1000 <= DANGER_MS;
            strip.node.toggleAttribute('data-danger', danger);
            clockPill?.toggleAttribute('data-danger', danger);
        },
        showScore(panel) {
            views.get(panel.id).showStats();
            const text = String(panel.score);
            const wider = text.length !== strip.values.get(panel.id).textContent.length;
            [strip, top].forEach(({ values }) => {
                values.get(panel.id).textContent = text;
            });
            if (wider) strip.fit();
        },
        cover(on) {
            grid.inert = on;
            stage.toggleAttribute('data-waiting', on);
            wait.hidden = ! on;
            wait.replaceChildren();
            if (! on) return;
            const mark = icon('wait');
            if (mark) wait.append(mark);
            wait.append(make('p', 'match-wait__title', i18n.mpWaitTitle), make('p', 'match-wait__text', i18n.mpWaitText));
        },
        fit() {
            if (! (stage.clientWidth > 0) || ! (stage.clientHeight > 0)) return null;
            const next = measureRoom(stage);

            if (room && ['width', 'height', 'low', 'small'].every((key) => room[key] === next[key])) return null;
            room = next;
            const layout = panelLayout({ count: panels.length, ...room });
            Object.entries(layout).forEach(([key, value]) => {
                stage.style.setProperty(`--match-${key}`, ['columns', 'rows'].includes(key) ? String(value) : `${value}px`);
            });

            stage.dataset.columns = String(layout.columns);
            strip.fit();

            return { side: layout.side, whole: playersFit(panels.length, room) };
        },
        clear() {
            stage.replaceChildren();
            stage.toggleAttribute('data-waiting', false);
            topScores?.replaceChildren();
        },
    };
}

import * as homeCardRound from '../../js/lib/home-cards-play.js';
import { rankPanels } from '../shared/game-core.js';
import { PLAYER_BONUS_MS, PLAYER_TIME_MS, buildColors, extendPlayerTime, fitGridSide, nextLevel, rand } from './core';

const CORRECT_POINTS = 10;
const WRONG_LOCK_MS = 1500;
const CORRECT_BEAT_MS = 250;
const TICK_MS = 200;
const PLAYER_WARNING_MS = 6000;
const PLAYER_DANGER_MS = 3000;

function formatClock(totalSeconds) {
    const seconds = Math.max(0, totalSeconds);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

function fill(template, values) {
    return Object.entries(values).reduce(
        (text, [key, value]) => text.replaceAll(`:${key}`, String(value)),
        String(template || ''),
    );
}

async function postAnalytics({ endpoint, playTokens }) {
    await fetch(endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': playTokens.csrf,
        },
        body: JSON.stringify({ play_token: playTokens.value }),
    });
}

function labelled(tag, className, label, visibleLabel = false) {
    const node = document.createElement(tag);
    node.className = className;
    const caption = document.createElement('span');
    caption.className = visibleLabel ? `${className}-label` : 'sr-only';
    caption.textContent = `${label} `;
    const value = document.createElement('span');
    node.append(caption, value);

    return { node, value };
}

function createPanelElement(panel, i18n, lockIcon, timeIcon) {
    const section = document.createElement('section');
    section.className = 'mp-panel';
    section.setAttribute('aria-label', panel.name);

    const head = document.createElement('header');
    head.className = 'mp-panel__head';
    const seat = document.createElement('span');
    seat.className = 'mp-panel__seat';
    seat.setAttribute('aria-hidden', 'true');
    seat.textContent = String(panel.id + 1);
    const title = document.createElement('h2');
    title.className = 'mp-panel__name';
    title.textContent = panel.name;
    const level = labelled('span', 'mp-panel__level', i18n.mpLevel, true);
    const score = labelled('strong', 'mp-panel__score', i18n.mpScore);
    head.append(seat, title, level.node, score.node);

    const time = document.createElement('div');
    time.className = 'mp-panel__time';
    const clock = labelled('span', 'mp-panel__clock', i18n.mpPlayerTime);
    const bar = document.createElement('span');
    bar.className = 'mp-panel__bar';
    bar.setAttribute('aria-hidden', 'true');
    const fill = document.createElement('span');
    fill.className = 'mp-panel__bar-fill';
    bar.append(fill);
    const over = document.createElement('span');
    over.className = 'sr-only';
    over.setAttribute('role', 'status');
    over.textContent = i18n.mpTimeUp;
    over.hidden = true;
    time.append(clock.node, bar, over);

    const body = document.createElement('div');
    body.className = 'mp-panel__body';
    const boardEl = document.createElement('div');
    boardEl.className = 'color-board mp-board';
    const lock = document.createElement('span');
    lock.className = 'mp-panel__lock';
    lock.setAttribute('aria-hidden', 'true');
    if (lockIcon) lock.append(lockIcon);
    const spent = document.createElement('span');
    spent.className = 'mp-panel__spent';
    spent.setAttribute('aria-hidden', 'true');
    if (timeIcon) spent.append(timeIcon);
    const spentText = document.createElement('span');
    spentText.textContent = i18n.mpTimeUp;
    spent.append(spentText);
    body.append(boardEl, lock, spent);

    section.append(head, time, body);

    return {
        section,
        levelEl: level.value,
        scoreEl: score.value,
        clockEl: clock.value,
        fillEl: fill,
        overEl: over,
        boardEl,
        body,
    };
}

function createScoreboard(panels, i18n, title) {
    const bar = document.createElement('div');
    bar.className = 'mp-scoreboard';
    bar.setAttribute('role', 'group');
    bar.setAttribute('aria-label', title);

    const time = document.createElement('div');
    time.className = 'mp-scoreboard__time';
    const timeCaption = document.createElement('span');
    timeCaption.className = 'mp-scoreboard__caption';
    timeCaption.textContent = i18n.mpTimeLeft;
    const clock = document.createElement('strong');
    clock.className = 'mp-scoreboard__clock';
    clock.textContent = '0:00';
    time.append(timeCaption, clock);

    const heading = document.createElement('p');
    heading.className = 'mp-scoreboard__title';
    heading.textContent = title;

    const list = document.createElement('ul');
    list.className = 'mp-scoreboard__scores';
    const values = new Map();

    panels.forEach((panel) => {
        const item = document.createElement('li');
        item.className = 'mp-scoreboard__score';
        const name = document.createElement('span');
        name.className = 'mp-scoreboard__name';
        name.textContent = panel.name;
        const value = document.createElement('strong');
        value.className = 'mp-scoreboard__value';
        value.textContent = '0';
        item.append(name, value);
        list.append(item);
        values.set(panel.id, value);
    });

    bar.append(time, heading, list);

    return { bar, clock, values };
}

export function startMultiplayerSession({
    stage,
    countdownPill,
    resultUi,
    stopUi,
    resultList,
    selection,
    i18n,
    title,
    defaultNames,
    isNameBlocked,
    analytics,
    lockIcon,
    checkIcon,
    timeIcon,
    playSound = () => {},
}) {
    const durationMs = selection.minutes * 60 * 1000;
    const panels = [];
    const views = new Map();
    const unlockTimers = new Map();
    const activePointers = new Map();
    const countdownValue = countdownPill.querySelector('strong');
    let deadline = 0;
    let remainingShown = -1;
    let tickId = 0;
    let finished = false;
    let destroyed = false;
    let analyticsSent = false;
    let resizeFrame = 0;
    let pausedAt = 0;

    stage.replaceChildren();

    const grid = document.createElement('div');
    grid.className = 'mp-grid';
    grid.dataset.count = String(selection.count);

    for (let index = 0; index < selection.count; index += 1) {
        const typed = String(selection.names[index] || '').trim();
        const fallback = defaultNames[index];
        const name = typed !== '' && !isNameBlocked(typed) ? typed : fallback;
        const panel = {
            id: index,
            name,
            level: 1,
            score: 0,
            wrongTaps: 0,
            boardEl: null,
            side: 0,
            lockedUntil: 0,
            lockLeft: 0,
            beating: false,
            beatTimer: 0,
            beatDue: 0,
            beatLeft: 0,
            oddTile: null,
            timeDeadline: 0,
            timeLeftMs: PLAYER_TIME_MS,
            timeShown: -1,
            out: false,
        };
        const view = createPanelElement(
            panel,
            i18n,
            lockIcon ? lockIcon.cloneNode(true) : null,
            timeIcon ? timeIcon.cloneNode(true) : null,
        );
        panel.boardEl = view.boardEl;
        views.set(panel.id, view);
        view.section.dataset.panel = String(panel.id);
        panels.push(panel);
        grid.append(view.section);
    }

    const scoreboard = createScoreboard(panels, i18n, title);
    stage.append(scoreboard.bar, grid);

    function renderStats(panel) {
        const view = views.get(panel.id);
        view.levelEl.textContent = String(panel.level);
        view.scoreEl.textContent = String(panel.score);
        scoreboard.values.get(panel.id).textContent = String(panel.score);
    }

    function renderPanelTime(panel, leftMs) {
        const view = views.get(panel.id);
        const seconds = Math.max(0, Math.ceil(leftMs / 1000));

        view.fillEl.style.width = `${Math.max(0, Math.min(100, (leftMs / PLAYER_TIME_MS) * 100))}%`;

        if (seconds === panel.timeShown) return;
        panel.timeShown = seconds;
        view.clockEl.textContent = String(seconds);
        view.section.dataset.time = leftMs <= PLAYER_DANGER_MS
            ? 'danger'
            : (leftMs <= PLAYER_WARNING_MS ? 'warning' : 'calm');
    }

    function addPlayerTime(panel, bonusMs) {
        const now = performance.now();
        const left = extendPlayerTime(panel.timeDeadline - now, bonusMs);
        panel.timeDeadline = now + left;
        renderPanelTime(panel, left);
    }

    function retirePanel(panel) {
        if (panel.out) return;
        panel.out = true;
        clearTimeout(unlockTimers.get(panel.id));
        clearTimeout(panel.beatTimer);
        panel.beatTimer = 0;
        panel.beating = false;
        setLocked(panel, false);
        const view = views.get(panel.id);
        view.section.dataset.over = '';
        view.overEl.hidden = false;
        renderPanelTime(panel, 0);
    }

    function measureBoard(panel) {
        const style = getComputedStyle(panel.boardEl);
        const number = (value) => Number.parseFloat(value) || 0;

        return {
            box: panel.boardEl.clientWidth,
            options: {
                inset: number(style.paddingLeft) + number(style.paddingRight),
                gap: number(style.columnGap),
            },
        };
    }

    function fitSide(panel) {
        const { box, options } = measureBoard(panel);

        return fitGridSide(panel.level, panel.side, box, options);
    }

    function drawBoard(panel) {
        const side = fitSide(panel);
        const total = side * side;
        const oddIndex = rand(0, total - 1);
        const colors = buildColors(panel.level);
        const tiles = [];

        for (let i = 0; i < total; i += 1) {
            const tile = document.createElement('div');
            tile.className = 'color-tile';
            tile.style.setProperty('--tile-color', i === oddIndex ? colors.odd : colors.base, 'important');
            if (i === oddIndex) panel.oddTile = tile;
            tiles.push(tile);
        }

        panel.side = side;
        panel.boardEl.style.setProperty('--grid-size', String(side));
        panel.boardEl.replaceChildren(...tiles);
    }

    function setLocked(panel, locked) {
        views.get(panel.id).section.toggleAttribute('data-locked', locked);
    }

    function armLock(panel, ms) {
        panel.lockedUntil = performance.now() + ms;
        setLocked(panel, true);
        clearTimeout(unlockTimers.get(panel.id));
        unlockTimers.set(panel.id, setTimeout(() => {
            if (!finished) setLocked(panel, false);
        }, ms));
    }

    function armBeat(panel, ms) {
        panel.beatDue = performance.now() + ms;
        panel.beatTimer = setTimeout(() => {
            panel.beatTimer = 0;
            panel.beating = false;
            if (!finished && !panel.out) drawBoard(panel);
        }, ms);
    }

    function confirmTile(panel, tile) {
        tile.classList.add('is-confirmed');
        if (checkIcon) tile.append(checkIcon.cloneNode(true));
        panel.beating = true;
        armBeat(panel, CORRECT_BEAT_MS);
    }

    function handleTap(panel, tile) {
        const now = performance.now();

        if (finished || pausedAt || panel.out || now >= deadline || now < panel.lockedUntil || panel.beating) return;

        if (tile === panel.oddTile) {
            panel.score += CORRECT_POINTS;
            panel.level = nextLevel(panel.level);
            renderStats(panel);
            addPlayerTime(panel, PLAYER_BONUS_MS);
            playSound('correct');
            confirmTile(panel, tile);
            return;
        }

        panel.wrongTaps += 1;
        playSound('wrong');
        armLock(panel, WRONG_LOCK_MS);
    }

    function onPointerDown(event) {
        const panel = panels[Number(event.currentTarget.dataset.panel)];
        const tile = event.target instanceof Element ? event.target.closest('.color-tile') : null;

        if (!panel || !tile || !panel.boardEl.contains(tile)) return;
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (activePointers.has(event.pointerId)) return;

        activePointers.set(event.pointerId, panel.id);
        handleTap(panel, tile);
    }

    function releasePointer(event) {
        activePointers.delete(event.pointerId);
    }

    panels.forEach((panel) => {
        panel.boardEl.dataset.panel = String(panel.id);
        panel.boardEl.addEventListener('pointerdown', onPointerDown);
        renderStats(panel);
        drawBoard(panel);
    });

    stage.addEventListener('pointerup', releasePointer);
    stage.addEventListener('pointercancel', releasePointer);

    function refitAll() {
        resizeFrame = 0;
        if (finished || destroyed) return;

        panels.forEach((panel) => {
            const next = fitSide(panel);
            if (!panel.beating && !panel.out && next !== panel.side) drawBoard(panel);
        });
    }

    const resizeObserver = typeof ResizeObserver === 'function'
        ? new ResizeObserver(() => {
            if (!resizeFrame) resizeFrame = requestAnimationFrame(refitAll);
        })
        : null;
    resizeObserver?.observe(stage);

    function showRemaining(seconds) {
        if (seconds === remainingShown) return;
        remainingShown = seconds;
        const clock = formatClock(seconds);
        if (countdownValue) countdownValue.textContent = clock;
        scoreboard.clock.textContent = clock;
    }

    function finish() {
        if (finished || destroyed) return;
        finished = true;
        homeCardRound.finish();
        clearInterval(tickId);
        showRemaining(0);

        panels.forEach((panel) => {
            clearTimeout(unlockTimers.get(panel.id));
            clearTimeout(panel.beatTimer);
            setLocked(panel, false);
            views.get(panel.id).section.dataset.over = '';
        });

        playSound('gameOver');

        const { ranked, winners, draw } = rankPanels(panels);

        resultList.replaceChildren(...ranked.map(({ panel, place }) => {
            const item = document.createElement('li');
            item.className = 'mp-ranking__item';
            if (place === 1) item.dataset.first = '';

            const placeEl = document.createElement('span');
            placeEl.className = 'mp-ranking__place';
            placeEl.textContent = String(place);
            const nameEl = document.createElement('span');
            nameEl.className = 'mp-ranking__name';
            nameEl.textContent = panel.name;
            const scoreEl = document.createElement('span');
            scoreEl.className = 'mp-ranking__score';
            scoreEl.textContent = `${i18n.mpScore}: ${panel.score}`;
            const mistakesEl = document.createElement('span');
            mistakesEl.className = 'mp-ranking__level';
            mistakesEl.textContent = `${i18n.mpMistakes}: ${panel.wrongTaps}`;
            item.append(placeEl, nameEl, scoreEl, mistakesEl);

            return item;
        }));

        stopUi.closeModal({ restoreFocus: false });
        resultUi.open({
            tone: draw ? 'finished' : 'won',
            title: draw ? i18n.mpDraw : fill(i18n.mpWinner, { name: winners[0].name }),
            message: i18n.mpNotSaved,
        });
    }

    function tick() {
        if (pausedAt) return;
        const now = performance.now();
        showRemaining(Math.ceil((deadline - now) / 1000));

        panels.forEach((panel) => {
            if (panel.out) return;
            const left = panel.timeDeadline - now;
            if (left <= 0) {
                retirePanel(panel);
                return;
            }
            renderPanelTime(panel, left);
        });

        if (now >= deadline || panels.every((panel) => panel.out)) finish();
    }

    function pingAnalytics() {
        if (analyticsSent || !analytics?.endpoint) return;
        analyticsSent = true;
        try {
            postAnalytics(analytics).catch(() => {});
        } catch (error) {
            analyticsSent = true;
        }
    }

    deadline = performance.now() + durationMs;
    showRemaining(Math.ceil(durationMs / 1000));
    panels.forEach((panel) => {
        panel.timeDeadline = performance.now() + PLAYER_TIME_MS;
        renderPanelTime(panel, PLAYER_TIME_MS);
    });
    tickId = setInterval(tick, TICK_MS);
    playSound('intro');
    pingAnalytics();

    function pause() {
        if (finished || destroyed || pausedAt) return;
        homeCardRound.pause();
        const now = performance.now();
        pausedAt = now;

        panels.forEach((panel) => {
            if (panel.out) return;
            panel.timeLeftMs = Math.max(0, panel.timeDeadline - now);
            if (now < panel.lockedUntil) {
                panel.lockLeft = panel.lockedUntil - now;
                clearTimeout(unlockTimers.get(panel.id));
            }
            if (panel.beatTimer) {
                panel.beatLeft = panel.beatDue - now;
                clearTimeout(panel.beatTimer);
                panel.beatTimer = 0;
            }
        });
    }

    function resume() {
        if (!pausedAt) return;
        const gap = performance.now() - pausedAt;
        pausedAt = 0;
        homeCardRound.resume();
        deadline += gap;

        panels.forEach((panel) => {
            if (panel.out) return;
            panel.timeDeadline = performance.now() + panel.timeLeftMs;
            if (panel.lockLeft > 0) armLock(panel, panel.lockLeft);
            if (panel.beatLeft > 0 && panel.beating) armBeat(panel, panel.beatLeft);
            panel.lockLeft = 0;
            panel.beatLeft = 0;
        });
    }

    function destroy() {
        if (destroyed) return;
        if (!finished) homeCardRound.stop();
        destroyed = true;
        finished = true;
        clearInterval(tickId);
        unlockTimers.forEach((id) => clearTimeout(id));
        panels.forEach((panel) => clearTimeout(panel.beatTimer));
        resizeObserver?.disconnect();
        if (resizeFrame) cancelAnimationFrame(resizeFrame);
        stage.removeEventListener('pointerup', releasePointer);
        stage.removeEventListener('pointercancel', releasePointer);
        stage.replaceChildren();
    }

    homeCardRound.start();

    return { destroy, pause, resume, getPanels: () => panels };
}

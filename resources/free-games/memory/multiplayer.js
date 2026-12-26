import { rankPanels } from '../shared/game-core.js';
import { GAME_TIME_SECONDS, MP_CORRECT_POINTS, PREP_TIME_SECONDS, buildSequence, nextPanelLevel } from './core.js';

const WRONG_BEAT_MS = 1500;
const ADVANCE_BEAT_MS = 600;
const TICK_MS = 200;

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

function createPanelElement(panel, i18n, lockIcon, skipIcon) {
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
    title.id = `mp-panel-${panel.id}-name`;
    title.textContent = panel.name;
    const level = labelled('span', 'mp-panel__level', i18n.mpLevel, true);
    const score = labelled('strong', 'mp-panel__score', i18n.mpScore);
    const levelEl = level.value;
    const scoreEl = score.value;
    head.append(seat, title, level.node, score.node);

    const phase = document.createElement('div');
    phase.className = 'mp-panel__phase';
    const statusEl = document.createElement('span');
    statusEl.className = 'mp-panel__status';
    const timerEl = document.createElement('span');
    timerEl.className = 'mp-panel__timer';
    const skipEl = document.createElement('button');
    skipEl.type = 'button';
    skipEl.className = 'mp-panel__skip';
    skipEl.hidden = true;
    if (skipIcon) skipEl.append(skipIcon);
    const skipLabel = document.createElement('span');
    skipLabel.id = `mp-panel-${panel.id}-ready`;
    skipEl.setAttribute('aria-labelledby', `${skipLabel.id} ${title.id}`);
    skipLabel.textContent = i18n.readyLabel;
    skipEl.append(skipLabel);
    phase.append(statusEl, timerEl, skipEl);

    const body = document.createElement('div');
    body.className = 'mp-panel__body';
    const boardEl = document.createElement('div');
    boardEl.className = 'game-board mp-board';
    const lock = document.createElement('span');
    lock.className = 'mp-panel__lock';
    lock.setAttribute('aria-hidden', 'true');
    if (lockIcon) lock.append(lockIcon);
    body.append(boardEl, lock);

    section.append(head, phase, body);

    return { section, levelEl, scoreEl, statusEl, timerEl, skipEl, boardEl };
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
    skipIcon,
    playSound = () => {},
}) {
    const durationMs = selection.minutes * 60 * 1000;
    const panels = [];
    const views = new Map();
    const activePointers = new Map();
    const countdownValue = countdownPill.querySelector('strong');
    let deadline = 0;
    let remainingShown = -1;
    let tickId = 0;
    let finished = false;
    let destroyed = false;
    let analyticsSent = false;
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
            sequence: [],
            step: 1,
            phase: 'idle',
            phaseDeadline: 0,
            phaseTicker: 0,
            beatTimer: 0,
            beatDue: 0,
            boardEl: null,
        };
        const view = createPanelElement(
            panel,
            i18n,
            lockIcon ? lockIcon.cloneNode(true) : null,
            skipIcon ? skipIcon.cloneNode(true) : null,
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

    function clearPanelTimers(panel) {
        clearInterval(panel.phaseTicker);
        clearTimeout(panel.beatTimer);
        panel.phaseTicker = 0;
        panel.beatTimer = 0;
        panel.beatDue = 0;
    }

    function armBeat(panel, ms) {
        panel.beatDue = performance.now() + ms;
        panel.beatTimer = setTimeout(() => startLevel(panel), ms);
    }

    function buildCards(panel, showSequence) {
        const cards = [];

        for (let i = 0; i < 16; i += 1) {
            const card = document.createElement('div');
            const position = panel.sequence.indexOf(i) + 1;
            card.className = 'card';
            card.dataset.val = String(position);

            if (showSequence && position > 0) {
                card.textContent = String(position);
                card.classList.add('active');
            } else if (!showSequence) {
                card.classList.add('hidden');
            }

            cards.push(card);
        }

        panel.boardEl.replaceChildren(...cards);
    }

    function revealSequence(panel) {
        panel.boardEl.querySelectorAll('.card').forEach((card) => {
            const value = Number(card.dataset.val);
            if (value > 0 && !card.classList.contains('correct')) {
                card.textContent = String(value);
                card.classList.remove('hidden');
                if (!card.classList.contains('wrong')) card.classList.add('active');
            }
        });
    }

    function setBeat(panel, on) {
        views.get(panel.id).section.toggleAttribute('data-locked', on);
    }

    function showPhaseClock(panel) {
        const left = Math.max(0, Math.ceil((panel.phaseDeadline - performance.now()) / 1000));
        views.get(panel.id).timerEl.textContent = String(left);

        return left;
    }

    function beginPhase(panel, phase, seconds, onElapsed) {
        clearInterval(panel.phaseTicker);
        panel.phase = phase;
        panel.phaseDeadline = performance.now() + seconds * 1000;
        showPhaseClock(panel);
        panel.phaseTicker = setInterval(() => {
            if (finished || destroyed || pausedAt) return;
            if (showPhaseClock(panel) <= 0) onElapsed(panel);
        }, TICK_MS);
    }

    function startLevel(panel) {
        if (finished || destroyed) return;
        const view = views.get(panel.id);
        clearPanelTimers(panel);
        setBeat(panel, false);
        panel.sequence = buildSequence(panel.level);
        panel.step = 1;
        buildCards(panel, true);
        view.statusEl.textContent = i18n.statusMemorize;
        view.skipEl.hidden = false;
        renderStats(panel);
        beginPhase(panel, 'preview', PREP_TIME_SECONDS, startTapPhase);
    }

    function startTapPhase(panel) {
        if (finished || destroyed || panel.phase !== 'preview') return;
        const view = views.get(panel.id);
        view.skipEl.hidden = true;
        view.statusEl.textContent = i18n.statusRepeat;
        buildCards(panel, false);
        beginPhase(panel, 'play', GAME_TIME_SECONDS, restartLevel);
    }

    function restartLevel(panel) {
        if (finished || destroyed || panel.phase === 'beat') return;
        clearPanelTimers(panel);
        panel.phase = 'beat';
        revealSequence(panel);
        setBeat(panel, true);
        armBeat(panel, WRONG_BEAT_MS);
    }

    function advanceLevel(panel) {
        clearPanelTimers(panel);
        panel.phase = 'beat';
        panel.level = nextPanelLevel(panel.level);
        renderStats(panel);
        armBeat(panel, ADVANCE_BEAT_MS);
    }

    function handleTap(panel, card) {
        if (finished || pausedAt || performance.now() >= deadline || panel.phase !== 'play') return;
        if (card.classList.contains('correct')) return;

        const value = Number(card.dataset.val);

        if (value > 0 && value === panel.step) {
            card.classList.remove('hidden');
            card.classList.add('correct');
            card.textContent = String(value);
            panel.score += MP_CORRECT_POINTS;
            panel.step += 1;
            playSound('correct');
            renderStats(panel);
            if (panel.step > panel.sequence.length) advanceLevel(panel);
            return;
        }

        card.classList.add('wrong');
        panel.wrongTaps += 1;
        playSound('wrong');
        restartLevel(panel);
    }

    function onPointerDown(event) {
        const panel = panels[Number(event.currentTarget.dataset.panel)];
        const card = event.target instanceof Element ? event.target.closest('.card') : null;

        if (!panel || !card || !panel.boardEl.contains(card)) return;
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (activePointers.has(event.pointerId)) return;

        activePointers.set(event.pointerId, panel.id);
        handleTap(panel, card);
    }

    function releasePointer(event) {
        activePointers.delete(event.pointerId);
    }

    function onSkip(event) {
        const panel = panels[Number(event.currentTarget.dataset.panel)];
        if (panel && !pausedAt && panel.phase === 'preview') startTapPhase(panel);
    }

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
        clearInterval(tickId);
        showRemaining(0);

        panels.forEach((panel) => {
            clearPanelTimers(panel);
            panel.phase = 'over';
            const view = views.get(panel.id);
            view.skipEl.hidden = true;
            setBeat(panel, false);
            view.section.dataset.over = '';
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
            const levelEl = document.createElement('span');
            levelEl.className = 'mp-ranking__level';
            levelEl.textContent = `${i18n.mpLevel}: ${panel.level}`;
            item.append(placeEl, nameEl, scoreEl, levelEl);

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
        const left = Math.ceil((deadline - performance.now()) / 1000);
        showRemaining(left);
        if (left <= 0) finish();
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

    panels.forEach((panel) => {
        const view = views.get(panel.id);
        panel.boardEl.dataset.panel = String(panel.id);
        view.skipEl.dataset.panel = String(panel.id);
        panel.boardEl.addEventListener('pointerdown', onPointerDown);
        view.skipEl.addEventListener('click', onSkip);
    });

    stage.addEventListener('pointerup', releasePointer);
    stage.addEventListener('pointercancel', releasePointer);

    deadline = performance.now() + durationMs;
    showRemaining(Math.ceil(durationMs / 1000));
    tickId = setInterval(tick, TICK_MS);
    panels.forEach(startLevel);
    playSound('intro');
    pingAnalytics();

    function pause() {
        if (finished || destroyed || pausedAt) return;
        const now = performance.now();
        pausedAt = now;

        panels.forEach((panel) => {
            if (!panel.beatTimer) return;
            clearTimeout(panel.beatTimer);
            panel.beatTimer = 0;
            panel.beatDue -= now;
        });
    }

    function resume() {
        if (!pausedAt) return;
        const gap = performance.now() - pausedAt;
        pausedAt = 0;
        deadline += gap;

        panels.forEach((panel) => {
            if (panel.phase === 'beat' && panel.beatDue > 0) {
                armBeat(panel, panel.beatDue);
                return;
            }
            if (panel.phaseTicker) panel.phaseDeadline += gap;
        });
    }

    function destroy() {
        if (destroyed) return;
        destroyed = true;
        finished = true;
        clearInterval(tickId);
        panels.forEach(clearPanelTimers);
        stage.removeEventListener('pointerup', releasePointer);
        stage.removeEventListener('pointercancel', releasePointer);
        stage.replaceChildren();
    }

    return { destroy, pause, resume, getPanels: () => panels };
}

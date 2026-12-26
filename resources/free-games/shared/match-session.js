import { rankPanels } from './game-core.js';
import { createMatchStage } from './match-stage.js';

const TICK_MS = 200;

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

function rankingItem({ panel, place }, i18n, detail) {
    const item = document.createElement('li');
    item.className = 'mp-ranking__item';
    if (place === 1) item.dataset.first = '';
    const cells = [
        ['place', String(place)],
        ['name', panel.name],
        ['score', `${i18n.mpScore}: ${panel.score}`],
        ['level', detail],
    ].map(([key, text]) => {
        const cell = document.createElement('span');
        cell.className = `mp-ranking__${key}`;
        cell.textContent = text;

        return cell;
    });
    item.append(...cells);

    return item;
}

export function startMatchSession({
    stage,
    clockPill,
    topScores,
    resultUi,
    stopUi,
    resultList,
    selection,
    i18n,
    title,
    defaultNames,
    isNameBlocked,
    analytics,
    icon = () => null,
    playSound = () => {},
    onFinish = () => {},
}, { look, tile, state, rules, round = null }) {
    const panels = Array.from({ length: selection.count }, (_, id) => {
        const typed = String(selection.names[id] || '').trim();

        return {
            id,
            name: typed !== '' && ! isNameBlocked(typed) ? typed : defaultNames[id],
            level: 1,
            score: 0,
            wrongTaps: 0,
            ...state(),
        };
    });
    const view = createMatchStage({ stage, clockPill, topScores, panels, i18n, title, icon, ...look });
    const activePointers = new Set();
    const pauses = new Set();
    let deadline = 0;
    let remainingShown = -1;
    let tickId = 0;
    let finished = false;
    let destroyed = false;
    let frozenAt = null;
    let side = 0;
    let fitFrame = 0;

    const game = rules({
        i18n,
        playSound,
        side: () => side,
        viewOf: (panel) => view.views.get(panel.id),
        showScore: view.showScore,
    });

    function showRemaining(seconds) {
        if (seconds === remainingShown) return;
        remainingShown = seconds;
        view.showClock(Math.max(0, seconds));
    }

    function pause(reason = 'stop') {
        if (finished || destroyed) return;
        pauses.add(reason);
        if (frozenAt !== null) return;
        round?.pause();
        frozenAt = performance.now();
        panels.forEach((panel) => game.freeze(panel, frozenAt));
    }

    function resume(reason = 'stop') {
        pauses.delete(reason);
        if (finished || destroyed || frozenAt === null || pauses.size > 0) return;
        const now = performance.now();
        const gap = now - frozenAt;
        frozenAt = null;
        round?.resume();
        deadline += gap;
        panels.forEach((panel) => game.thaw(panel, gap, now));
    }

    function settle({ whole }) {
        if (whole) {
            view.cover(false);
            resume('size');
        } else {
            pause('size');
            view.cover(true);
        }
    }

    function fit() {
        fitFrame = 0;
        if (finished || destroyed) return;
        const next = view.fit();
        if (! next) return;
        side = next.side;
        if (next.whole) panels.forEach((panel) => game.fit?.(panel));
        settle(next);
    }

    function finish() {
        if (finished || destroyed) return;
        finished = true;
        round?.finish();
        clearInterval(tickId);
        stopListening();
        showRemaining(0);
        panels.forEach((panel) => {
            game.close(panel);
            view.views.get(panel.id).section.toggleAttribute('data-over', true);
        });
        playSound('gameOver');

        const { ranked, winners, draw } = rankPanels(panels);
        resultList.replaceChildren(...ranked.map((entry) => rankingItem(entry, i18n, game.detail(entry.panel))));
        stopUi.closeModal({ restoreFocus: false });
        onFinish();
        resultUi.open({
            tone: draw ? 'finished' : 'won',
            title: draw ? i18n.mpDraw : fill(i18n.mpWinner, { name: winners[0].name }),
            message: i18n.mpNotSaved,
        });
    }

    function tick() {
        if (frozenAt !== null) return;
        const now = performance.now();
        showRemaining(Math.ceil((deadline - now) / 1000));

        if (now < deadline) {
            panels.forEach((panel) => game.tick(panel, now));
        }

        if (now >= deadline || game.isOver?.(panels)) finish();
    }

    const running = () => ! finished && ! destroyed && frozenAt === null && performance.now() < deadline;

    function onPointerDown(event) {
        const panel = panels[Number(event.currentTarget.dataset.panel)];
        const pressed = event.target instanceof Element ? event.target.closest(tile) : null;

        if (! panel || ! pressed || ! view.views.get(panel.id).board.contains(pressed)) return;
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (activePointers.has(event.pointerId)) return;

        activePointers.add(event.pointerId);
        if (running()) game.press(panel, pressed, performance.now());
    }

    function releasePointer(event) {
        activePointers.delete(event.pointerId);
    }

    function stopListening() {
        window.removeEventListener('pointerup', releasePointer);
        window.removeEventListener('pointercancel', releasePointer);
    }

    panels.forEach((panel) => {
        const { board, ready } = view.views.get(panel.id);
        board.addEventListener('pointerdown', onPointerDown);
        ready?.addEventListener('click', () => {
            if (running()) game.ready(panel);
        });
    });
    window.addEventListener('pointerup', releasePointer);
    window.addEventListener('pointercancel', releasePointer);

    const watcher = typeof ResizeObserver === 'function'
        ? new ResizeObserver(() => {
            if (! fitFrame) fitFrame = requestAnimationFrame(fit);
        })
        : null;

    round?.start();
    const now = performance.now();
    deadline = now + selection.minutes * 60 * 1000;
    showRemaining(selection.minutes * 60);
    const first = view.fit();
    side = first?.side ?? 0;
    panels.forEach((panel) => {
        view.showScore(panel);
        game.start(panel, now);
    });
    tickId = setInterval(tick, TICK_MS);
    playSound('intro');

    if (analytics?.endpoint) {
        postAnalytics(analytics).catch(() => {});
    }

    if (first?.whole === false) settle(first);
    watcher?.observe(stage);

    function destroy() {
        if (destroyed) return;
        if (! finished) round?.stop();
        destroyed = true;
        finished = true;
        clearInterval(tickId);
        panels.forEach((panel) => game.close(panel));
        watcher?.disconnect();
        if (fitFrame) cancelAnimationFrame(fitFrame);
        stopListening();
        view.clear();
    }

    return { destroy, pause, resume, getPanels: () => panels };
}

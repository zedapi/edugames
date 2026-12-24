import {
    activeTotal,
    addActive,
    adoptCohort,
    clearActive,
    randomId,
    sendEvents,
    setActiveSent,
    takeVisit,
} from './home-cards-events.js';

const ACTIVE_GOAL_MS = 60 * 1000;
const SAVE_INTERVAL_MS = 5 * 1000;
const MIN_TICK_MS = 20;
const MAX_STEP_MS = 10 * 1000;
const ARRIVAL_LIMIT_MS = 60 * 1000;
const ROUND_LIMIT_MS = 48 * 60 * 60 * 1000;
const BATCH_LIMIT = 20;

let page = null;

function quietly(action) {
    return (...args) => {
        if (page === null) {
            return;
        }

        try {
            action(...args);
        } catch {}
    };
}

function readBoot() {
    return JSON.parse(document.querySelector('script[data-home-cards-play]')?.textContent || 'null');
}

function gateMode() {
    return page.guestGate()?.mode ?? null;
}

function saveCard() {
    try {
        history.replaceState({ ...history.state, homeCard: page.card }, '');
    } catch {}
}

function keepCard() {
    const card = history.state?.homeCard ?? null;

    if (card !== null && performance.getEntriesByType('navigation')[0]?.type === 'navigate') {
        saveCard();

        return;
    }

    page.card = card;
}

function arrive() {
    const entry = takeVisit();

    if (!page.counted) {
        send({ event: 'opened', game: page.game });

        return;
    }

    if (entry?.path !== location.pathname || !(Date.now() - entry.at <= ARRIVAL_LIMIT_MS)) {
        keepCard();

        return;
    }

    page.card = { context: entry.context, slot: entry.slot, visit: entry.visit, activeMs: 0, sent: false };
    saveCard();
    send({ event: 'arrived', ...cardFields() });
}

function cardFields() {
    return page.card ? { slot: page.card.slot, visit: page.card.visit } : {};
}

function nextBatch() {
    const alone = page.queue.findIndex(({ event }) => event === 'played_60s');

    return page.queue.splice(0, alone === -1 ? BATCH_LIMIT : Math.min(Math.max(alone, 1), BATCH_LIMIT));
}

async function pump(immediately = false) {
    while (page.queue.length > 0 && (immediately || page.inFlight === 0)) {
        const request = deliver(nextBatch());

        if (!immediately) {
            await request;
        }
    }
}

async function deliver(events) {
    page.inFlight += 1;

    const inCard = events.some(({ slot }) => slot !== undefined);
    const answer = await sendEvents(page.url, inCard ? page.card.context : null, events);

    page.inFlight -= 1;

    try {
        receive(events, answer);
    } catch {}
}

function receive(events, answer) {
    const ignored = answer?.ignored > 0;
    const isGoal = events[0].event === 'played_60s';

    advance();

    const savedMs = Math.min(page.latest?.savedMs ?? 0, activeTotal(page.game).ms);

    if (adoptCohort(answer) || (ignored && isGoal)) {
        if (ignored) {
            forgetRounds();
        }

        restartTotal(ignored ? 0 : savedMs, isGoal && !ignored);
        schedule();
    }
}

function forgetRounds() {
    [page.latest, ...page.rounds].forEach((round) => {
        if (round) {
            round.dayMs = 0;
            round.savedMs = 0;
        }
    });
}

function restartTotal(keptMs, goalAccepted) {
    clearActive(page.game);
    addActive(page.game, keptMs);

    const queued = page.queue.findIndex(({ event }) => event === 'played_60s');

    if (goalAccepted || (queued !== -1 && keptMs >= ACTIVE_GOAL_MS)) {
        setActiveSent(page.game);
    } else if (queued !== -1) {
        page.queue.splice(queued, 1);
    }
}

function send(event) {
    page.queue.push(event);
    pump();
}

function advance() {
    const { round } = page;

    if (!round || round.since === null) {
        return;
    }

    const now = performance.now();
    const wallNow = Date.now();
    const elapsed = now - round.since;
    const passed = Math.min(elapsed, MAX_STEP_MS);

    round.stoodStill = round.stoodStill || Math.max(elapsed, wallNow - round.wallSince) > MAX_STEP_MS;
    round.since = now;
    round.wallSince = wallNow;
    round.clockMs += passed;
    round.dayMs += passed;
    round.cardMs += passed;
}

function save(round) {
    if (!round.confirmed) {
        return;
    }

    if (round.dayMs > 0) {
        addActive(page.game, round.dayMs);
        round.savedMs += round.dayMs;
        round.dayMs = 0;
    }

    const total = activeTotal(page.game);

    if (total.ms >= ACTIVE_GOAL_MS && !total.sent) {
        setActiveSent(page.game);
        send({ event: 'played_60s', game: page.game });
    }

    if (!page.card || round.cardMs <= 0) {
        return;
    }

    page.card.activeMs += round.cardMs;
    round.cardMs = 0;

    const reached = page.card.activeMs >= ACTIVE_GOAL_MS && !page.card.sent;

    page.card.sent = page.card.sent || reached;
    saveCard();

    if (reached) {
        send({ event: 'card_played_60s', game: page.game, ...cardFields() });
    }
}

function untilGoal(round) {
    const total = activeTotal(page.game);
    const waits = [SAVE_INTERVAL_MS];

    if (round.confirmed && !total.sent) {
        waits.push(ACTIVE_GOAL_MS - total.ms - round.dayMs);
    }

    if (round.confirmed && page.card && !page.card.sent) {
        waits.push(ACTIVE_GOAL_MS - page.card.activeMs - round.cardMs);
    }

    return Math.max(MIN_TICK_MS, Math.ceil(Math.min(...waits)));
}

function schedule() {
    clearTimeout(page.timer);
    page.timer = null;

    if (page.round && page.round.since !== null) {
        page.timer = setTimeout(tick, untilGoal(page.round));
    }
}

const tick = quietly(() => {
    dropOldRound();

    if (page.round) {
        advance();
        save(page.round);
    }

    schedule();
});

function runClock() {
    const { round } = page;

    if (!round) {
        return;
    }

    const runs = !round.paused && !page.hidden && document.visibilityState === 'visible' && gateMode() === null;

    if (runs && round.since === null) {
        round.since = performance.now();
        round.wallSince = Date.now();
    } else if (!runs) {
        advance();
        round.since = null;
        round.stoodStill = true;
        save(round);
    }

    schedule();
}

function dropOldRound() {
    if (page.round && Date.now() - page.round.startedAt > ROUND_LIMIT_MS) {
        endRound(false);
    }
}

function confirmOnceShown(round) {
    if (page.wasShown) {
        confirmRound(round);
    } else {
        page.unshown.add(round);
    }
}

function noteShown() {
    if (page.wasShown || document.visibilityState !== 'visible') {
        return;
    }

    page.wasShown = true;
    page.unshown.forEach(confirmRound);
    page.unshown.clear();
}

function confirmRound(round) {
    if (round.confirmed || !page.rounds.has(round)) {
        return;
    }

    if (gateMode() === 'hard') {
        page.rounds.delete(round);

        if (page.round === round) {
            page.round = null;
            schedule();
        }

        return;
    }

    round.confirmed = true;
    send({ event: 'round_started', game: page.game, round: round.id, ...cardFields() });
    advance();
    save(round);

    if (page.round === round) {
        schedule();
    } else {
        closeRound(round);
    }
}

function closeRound(round) {
    page.rounds.delete(round);

    if (round.finished) {
        send({ event: 'finished', game: page.game, round: round.id, ...cardFields() });
    }
}

function endRound(finished, roundMs = 0) {
    const { round } = page;

    if (!round) {
        return;
    }

    advance();

    if (!round.stoodStill && roundMs > round.clockMs) {
        round.dayMs += roundMs - round.clockMs;
        round.cardMs += roundMs - round.clockMs;
    }

    round.finished = finished;
    round.since = null;
    page.round = null;
    schedule();

    if (round.confirmed) {
        save(round);
        closeRound(round);
    } else if (round.endsWait) {
        confirmOnceShown(round);
    }
}

export function boot({ guestGate = () => null, playRecorded = Promise.resolve() } = {}) {
    if (page !== null) {
        return;
    }

    try {
        const data = readBoot();

        if (!data) {
            return;
        }

        page = {
            url: data.url,
            game: data.game,
            counted: data.counted === true,
            guestGate,
            playRecorded,
            card: null,
            round: null,
            latest: null,
            rounds: new Set(),
            unshown: new Set(),
            wasShown: document.visibilityState === 'visible',
            queue: [],
            inFlight: 0,
            timer: null,
            hidden: false,
        };
        arrive();

        const leave = quietly(() => {
            runClock();
            pump(true);
        });

        document.addEventListener('visibilitychange', quietly(() => {
            dropOldRound();

            if (document.visibilityState === 'hidden') {
                leave();
            } else {
                runClock();
                noteShown();
            }
        }));
        window.addEventListener('pagehide', quietly(() => {
            page.hidden = true;
            leave();
        }));

        if (page.card) {
            window.addEventListener('beforeunload', quietly(() => {
                advance();

                if (page.round) {
                    save(page.round);
                }
            }));
        }

        window.addEventListener('pageshow', quietly(() => {
            page.hidden = false;
            dropOldRound();
            runClock();
        }));

        const gate = document.querySelector('[data-guest-gate]');

        if (gate) {
            new MutationObserver(quietly(runClock)).observe(gate, { attributes: true, attributeFilter: ['hidden'] });
        }
    } catch {}
}

export const start = quietly(({ until = null } = {}) => {
    if (!page.counted) {
        return;
    }

    endRound(false);

    const round = {
        id: randomId(),
        startedAt: Date.now(),
        since: null,
        wallSince: 0,
        clockMs: 0,
        dayMs: 0,
        savedMs: 0,
        cardMs: 0,
        paused: false,
        stoodStill: false,
        confirmed: false,
        finished: false,
        endsWait: until !== null,
    };
    const confirm = quietly(() => confirmOnceShown(round));

    page.round = round;
    page.latest = round;
    page.rounds.add(round);
    runClock();
    Promise.all([page.playRecorded, until]).then(confirm, confirm);
});

export const pause = quietly(() => {
    dropOldRound();

    if (page.round) {
        page.round.paused = true;
        runClock();
    }
});

export const resume = quietly(() => {
    dropOldRound();

    if (page.round) {
        page.round.paused = false;
        runClock();
    }
});

export const stop = quietly(() => endRound(false));

export const finish = quietly(({ roundMs = 0 } = {}) => {
    dropOldRound();
    endRound(true, roundMs);
});

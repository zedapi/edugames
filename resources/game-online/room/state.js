const RESULT_DELAY_MS = 900;
const SIDES = ["host", "guest"];
const BOUND_TO_MATCH = ["game:answer:self", "game:answer:opponent", "game:tick", "game:ended"];
const SEAT_GONE = ["room_not_found", "not_in_room", "kicked", "room_finished", "room_full", "match_in_progress"];
const FORM_REFUSALS = ["name_too_short", "name_not_allowed", "rate_limited", "server_error", "offline", "timeout"];

const noWatched = () => ({ host: null, guest: null, activeSide: "" });

const noMatch = () => ({
    question: null,
    chosenIndex: null,
    answer: null,
    nextAt: null,
    waitMs: 0,
    dealtOut: false,
    attemptUsed: false,
    ending: null,
    resultAt: null,
    rematchClosed: null,
    rematchUntil: null,
    watched: noWatched(),
});

const noRoom = () => ({
    code: "",
    status: "",
    phase: null,
    matchId: "",
    pastMatches: [],
    mode: "",
    subjectName: "",
    language: "",
    math: null,
    timeLimitSec: 0,
    remainingSec: 0,
    visibility: "",
    voiceAllowed: false,
    absenceMs: null,
    waitDeadlineAt: null,
    stepsToWin: 0,
    canStart: false,
    opponentType: "",
    bot: null,
    spectatorCount: 0,
    players: { host: null, guest: null },
    away: "",
    lead: 0,
    startsAt: null,
    why: "",
    endsAt: null,
    pausedUntil: null,
    rematch: null,
    ...noMatch(),
});

export function initialState({ mySide = "", screen = "checking" } = {}) {
    return derive({
        ...noRoom(),
        screen,
        entry: screen,
        connection: "idle",
        lostAt: null,
        mySide: sideOf(mySide),
        offer: null,
        refusal: null,
        replaced: false,
        closed: null,
    });
}

function sideOf(value) {
    return SIDES.includes(value) ? value : "";
}

function same(left, right) {
    if (left === right) {
        return true;
    }
    if (!left || !right || typeof left !== "object" || typeof right !== "object") {
        return false;
    }
    const keys = Object.keys(left);
    return keys.length === Object.keys(right).length && keys.every((key) => key in right && same(left[key], right[key]));
}

function screenOf(state) {
    if (state.closed) {
        return "closed";
    }
    if (state.replaced) {
        return "replaced";
    }
    if (state.connection === "updating") {
        return "updating";
    }
    if (state.connection === "session_ended" && state.status !== "finished") {
        return "session_ended";
    }
    switch (state.status) {
        case "waiting":
        case "ready":
            return "lobby";
        case "paused":
            return "paused";
        case "finished":
            return "result";
        case "active":
            break;
        default:
            return state.entry;
    }
    if (state.phase === "countdown") {
        return "countdown";
    }
    if (state.phase === "tiebreak") {
        return "tiebreak";
    }
    const holding = !!(state.answer || (!state.question && state.nextAt));
    if (state.players[state.mySide]?.exhausted && (state.dealtOut || !holding)) {
        return "finished_waiting";
    }
    return holding ? "hold" : "question";
}

function derive(state) {
    return { ...state, screen: screenOf(state) };
}

function playerOf(player) {
    if (!player) {
        return null;
    }
    return {
        name: player.name || "",
        score: Number(player.score || 0),
        connected: !!player.connected,
        ready: !!player.ready,
        exhausted: !!player.exhausted,
        voiceEnabled: !!player.voiceEnabled,
        isBot: !!player.isBot,
        nextAt: player.nextAt || null,
        wrong: Number(player.wrong || 0),
        answered: Number(player.answered || 0),
        total: Number(player.total || 0),
        away: !!player.away,
        left: !!player.left,
    };
}

function awayOf(players, status) {
    const host = !!players.host?.away;
    const guest = status !== "waiting" && !!players.guest?.away;
    if (host && guest) {
        return "both";
    }
    if (host) {
        return "host";
    }
    return guest ? "guest" : "";
}

function questionOf(payload) {
    return {
        seq: payload.seq,
        text: payload.question || "",
        options: [...(payload.options || [])],
        imageUrl: payload.imageUrl || "",
        imageUnavailable: !!payload.imageUnavailable,
    };
}

function watchedOf(entry) {
    if (!entry) {
        return null;
    }
    return {
        ...questionOf(entry),
        answered: !!entry.answered,
        selectedIndex: entry.selectedIndex ?? -1,
        correctIndex: entry.correctIndex ?? -1,
        isCorrect: !!entry.isCorrect,
        playerName: entry.playerName || "",
    };
}

function isForeign(state, payload) {
    return !!payload.matchId && !!state.matchId && payload.matchId !== state.matchId;
}

function changeMatch(state, matchId) {
    if (!matchId || matchId === state.matchId) {
        return state;
    }
    if (!state.matchId) {
        return { ...state, matchId };
    }
    return { ...state, ...noMatch(), matchId, pastMatches: [...state.pastMatches, state.matchId] };
}

function resultAt(state, at, running) {
    if (!state.mySide) {
        return running && (state.watched.host || state.watched.guest) ? at + RESULT_DELAY_MS : at;
    }
    return state.answer?.at ? Math.max(at, state.answer.at + RESULT_DELAY_MS) : at;
}

function applyRoom(state, room, at) {
    if (!room) {
        return state;
    }
    let next = state;
    if (room.code && state.code && room.code !== state.code) {
        next = { ...next, ...noRoom() };
    }
    next = changeMatch(next, room.matchId);
    const players = { host: playerOf(room.players?.host), guest: playerOf(room.players?.guest) };
    const status = room.status || "";
    const phase = room.phase || null;
    next = {
        ...next,
        code: room.code || next.code,
        status,
        phase,
        mode: room.mode || "",
        subjectName: room.subject?.name || "",
        language: room.subject?.language || "",
        math: room.math || null,
        timeLimitSec: Number(room.timeLimitSec || 0),
        remainingSec: Number(room.remainingSec || 0),
        visibility: room.visibility || "",
        voiceAllowed: !!room.voiceAllowed,
        absenceMs: typeof room.absenceMs === "number" ? room.absenceMs : null,
        waitDeadlineAt: room.waitDeadlineAt || null,
        stepsToWin: Number(room.stepsToWin || 0),
        canStart: !!room.canStart,
        opponentType: room.opponentType || "",
        bot: room.bot || null,
        spectatorCount: Number(room.spectatorCount || 0),
        players,
        away: awayOf(players, status),
        lead: Number(room.lead ?? (players.host?.score || 0) - (players.guest?.score || 0)),
        startsAt: room.startsAt || null,
        endsAt: room.endsAt || null,
        pausedUntil: room.pausedUntil || null,
        rematch: room.rematch || null,
        rematchUntil: room.rematchUntil || null,
        attemptUsed: !!room.attemptUsed,
        offer: null,
        refusal: null,
    };
    if (next.rematch) {
        next.rematchClosed = null;
    }
    const quiet = ["waiting", "ready", "paused"].includes(status) || (status === "active" && phase === "countdown");
    if (quiet) {
        next = { ...next, question: null, chosenIndex: null, answer: null, waitMs: 0, watched: noWatched() };
    } else if (!next.mySide && room.spectatorQuestions) {
        next.watched = {
            host: watchedOf(room.spectatorQuestions.host),
            guest: watchedOf(room.spectatorQuestions.guest),
            activeSide: room.spectatorQuestions.activeSide || "",
        };
    }
    if (!next.answer) {
        next.nextAt = next.question ? null : players[next.mySide]?.nextAt || null;
    }
    if (status === "finished") {
        next.ending = next.ending || {
            winner: room.winner || "",
            reason: room.finishReason || "",
            forfeitSide: "",
            mistakes: [],
            replay: false,
            scores: { host: players.host?.score || 0, guest: players.guest?.score || 0 },
        };
        next.resultAt = next.resultAt ?? resultAt(next, at, state.status === "active");
    } else {
        next.ending = null;
        next.resultAt = null;
    }
    return next;
}

function applySeat(state, answer, at) {
    const side = answer.youSide ?? answer.side;
    const next = {
        ...state,
        mySide: side === undefined ? state.mySide : sideOf(side),
        code: state.code || answer.code || "",
        replaced: false,
        refusal: null,
    };
    return applyRoom(next, answer.state, at);
}

function applyResolve(state, answer) {
    if (state.status) {
        return state;
    }
    if (!answer.ok) {
        return { ...state, entry: "refused", offer: null, refusal: refusalOf(answer) };
    }
    const offer = {
        code: answer.code || "",
        status: answer.status || "",
        subjectName: answer.subjectName || "",
        hostName: answer.hostName || "",
        mode: answer.mode || "",
        operations: answer.operations || null,
        difficulty: answer.difficulty || "",
        timeLimitSec: Number(answer.timeLimitSec || 0),
        visibility: answer.visibility || "",
        hostAway: !!answer.hostAway,
        ownSeat: answer.ownSeat || "",
    };
    return offer.ownSeat
        ? { ...state, entry: "refused", offer, refusal: { error_code: "same_account", params: {}, error: "" } }
        : { ...state, entry: "join", offer, refusal: null };
}

function refusalOf(answer) {
    return { error_code: answer.error_code || "", params: answer.params || {}, error: answer.error || "" };
}

function applyJoin(state, answer, at) {
    if (answer.ok) {
        return applySeat(state, answer, at);
    }
    const entry = FORM_REFUSALS.includes(answer.error_code) ? state.entry : "refused";
    return { ...state, entry, refusal: refusalOf(answer) };
}

function applyQuestion(state, payload) {
    if (!state.mySide || payload.side !== state.mySide) {
        return state;
    }
    const opens = !payload.exhausted && isForeign(state, payload);
    if (!opens && (isForeign(state, payload) || !["", "active"].includes(state.status))) {
        return state;
    }
    let next = changeMatch(state, payload.matchId);
    if (opens) {
        const mine = next.players[next.mySide];
        next = {
            ...next,
            status: "active",
            phase: "play",
            players: mine ? { ...next.players, [next.mySide]: { ...mine, exhausted: false } } : next.players,
        };
    }
    const player = next.players[next.mySide];
    if (payload.exhausted) {
        const players = player ? { ...next.players, [next.mySide]: { ...player, exhausted: true } } : next.players;
        return { ...next, players, dealtOut: true };
    }
    if (next.question?.seq === payload.seq) {
        return next;
    }
    return {
        ...next,
        phase: next.phase === "countdown" ? "play" : next.phase,
        question: questionOf(payload),
        chosenIndex: null,
        answer: null,
        nextAt: null,
        waitMs: 0,
        dealtOut: false,
    };
}

function applySelfAnswer(state, payload, at) {
    if (!state.question || state.question.seq !== payload.seq || state.answer) {
        return state;
    }
    return {
        ...state,
        chosenIndex: payload.selectedIndex,
        answer: {
            seq: payload.seq,
            chosenIndex: payload.selectedIndex,
            rightIndex: payload.correctIndex,
            isCorrect: !!payload.isCorrect,
            at,
        },
        nextAt: payload.nextAt || null,
        waitMs: Number(payload.waitMs || 0),
    };
}

function applyWatched(state, payload) {
    if (state.mySide || !SIDES.includes(payload.side) || ["paused", "finished"].includes(state.status)) {
        return state;
    }
    return { ...state, watched: { ...state.watched, [payload.side]: watchedOf(payload), activeSide: payload.side } };
}

function applyReturn(state, answer, at) {
    if (answer.ok) {
        return applySeat({ ...state, closed: null }, answer, at);
    }
    const refusal = refusalOf(answer);
    return state.replaced && SEAT_GONE.includes(refusal.error_code)
        ? { ...state, ...noRoom(), mySide: "", replaced: false, entry: "refused", refusal }
        : { ...state, refusal };
}

function applyEnding(state, payload, at) {
    const next = changeMatch(state, payload.matchId);
    const scores = {
        host: Number(payload.scores?.host || 0),
        guest: Number(payload.scores?.guest || 0),
    };
    const players = { ...next.players };
    SIDES.forEach((side) => {
        if (players[side]) {
            players[side] = { ...players[side], score: scores[side] };
        }
    });
    const ended = {
        ...next,
        status: "finished",
        phase: null,
        players,
        lead: scores.host - scores.guest,
        startsAt: null,
        endsAt: null,
        pausedUntil: null,
        rematchUntil: payload.rematchUntil || next.rematchUntil,
        ending: {
            winner: payload.winner || "",
            reason: payload.reason || "",
            forfeitSide: payload.forfeitSide || "",
            mistakes: payload.mistakes || [],
            replay: !!payload.replay,
            scores,
        },
    };
    ended.resultAt = ended.resultAt ?? resultAt(ended, at, state.status === "active");
    return ended;
}

function applyCountdown(state, payload) {
    const next = changeMatch(state, payload.matchId);
    return {
        ...next,
        ...noMatch(),
        attemptUsed: next.attemptUsed,
        status: "active",
        phase: payload.why === "tiebreak" ? "tiebreak" : "countdown",
        startsAt: payload.startsAt || null,
        why: payload.why || "",
        pausedUntil: null,
        rematch: null,
    };
}

function apply(state, type, payload, at) {
    switch (type) {
        case "connection":
            return {
                ...state,
                connection: payload.status,
                lostAt: payload.status === "online" ? null : (state.lostAt ?? at),
                replaced: state.replaced || payload.status === "replaced",
            };
        case "entry":
            return { ...state, entry: payload.screen };
        case "seat:replaced":
            return { ...state, replaced: true };
        case "room:return":
            return applyReturn(state, payload, at);
        default:
            break;
    }
    if (state.closed) {
        return state;
    }
    if (payload.matchId && state.pastMatches.includes(payload.matchId)) {
        return state;
    }
    if (BOUND_TO_MATCH.includes(type) && isForeign(state, payload)) {
        return state;
    }
    switch (type) {
        case "room:state":
            return applyRoom(state, payload, at);
        case "room:you":
            return { ...state, mySide: sideOf(payload.side), code: payload.code || state.code };
        case "room:sync":
            if (payload.ok) {
                return applySeat(state, payload, at);
            }
            if (payload.error_code !== "not_in_room" || !state.status) {
                return state;
            }
            return state.status === "finished"
                ? { ...state, rematch: null, rematchUntil: at }
                : { ...state, ...noRoom(), mySide: "", entry: "checking" };
        case "room:create":
            return payload.ok ? applySeat(state, payload, at) : { ...state, refusal: refusalOf(payload) };
        case "room:join":
        case "room:joinByInvite":
            return applyJoin(state, payload, at);
        case "room:watch:join":
            return payload.ok ? applySeat(state, payload, at) : { ...state, ...noRoom(), entry: "refused", refusal: refusalOf(payload) };
        case "room:resolve":
        case "invite:resolve":
            return applyResolve(state, payload);
        case "match:countdown":
            return applyCountdown(state, payload);
        case "game:question":
            return applyQuestion(state, payload);
        case "game:answer:self":
            return applySelfAnswer(state, payload, at);
        case "game:question:spectator":
        case "game:answer:spectator":
            return applyWatched(state, payload);
        case "game:tick":
            return state.status === "active" ? { ...state, remainingSec: Number(payload.remainingSec || 0) } : state;
        case "game:ended":
            return applyEnding(state, payload, at);
        case "room:rematch:closed":
            return { ...state, rematch: null, rematchClosed: { why: payload.why || "", by: payload.by || "" } };
        case "room:closed":
            return state.status === "finished" ? state : { ...state, closed: { code: payload.code || "", reason: payload.reason || "" } };
        case "answer:chosen":
            return state.question && !state.answer && state.chosenIndex === null
                ? { ...state, chosenIndex: payload.optionIndex }
                : state;
        case "answer:failed":
            return state.question?.seq === payload.seq && !state.answer ? { ...state, chosenIndex: null } : state;
        default:
            return state;
    }
}

export function reduce(state, event) {
    const next = apply(state, event?.type, event?.payload || {}, Number(event?.at || 0));
    if (next === state) {
        return state;
    }
    const derived = derive(next);
    return same(state, derived) ? state : derived;
}

export function myPlayer(state) {
    return state.players[state.mySide] || null;
}

export function otherPlayer(state) {
    if (!state.mySide) {
        return null;
    }
    return state.players[state.mySide === "host" ? "guest" : "host"];
}

export function canAnswer(state, serverNow) {
    return (
        state.connection === "online" &&
        (state.screen === "question" || state.screen === "tiebreak") &&
        !!state.question &&
        !state.answer &&
        state.chosenIndex === null &&
        (!state.startsAt || serverNow >= state.startsAt) &&
        (!state.endsAt || serverNow < state.endsAt)
    );
}

export function rightAnswers(player) {
    return Math.max(0, (player?.answered || 0) - (player?.wrong || 0));
}

export function stepsAhead(state, side) {
    return Math.max(0, side === "host" ? state.lead : -state.lead);
}

export function outcomeFor(state, side) {
    const winner = state.ending?.winner || "";
    if (!winner || !SIDES.includes(side)) {
        return winner;
    }
    if (winner === "draw") {
        return "draw";
    }
    return winner === side ? "won" : "lost";
}

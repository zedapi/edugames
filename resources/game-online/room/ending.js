import { choosePlural } from "../../js/lib/plural-choice.js";
import { otherPlayer, outcomeFor } from "./state.js";

const MOMENTS = { host: "blue-win", guest: "red-win" };
const OTHER_SIDE = { host: "guest", guest: "host" };
const WALKOVERS = ["forfeit", "disconnect"];

const nameOf = (state, side) => state.players[side]?.name || "";

function reasonOf(state, t, locale) {
    const { winner, reason, forfeitSide } = state.ending;
    if (!winner || reason === "unfinished") {
        return t("screens.result.unfinished_text");
    }
    if (reason === "rope") {
        const key = winner === state.mySide ? "rope_won" : `rope_${winner}`;
        const count = Math.abs(state.lead);
        return choosePlural(t(`screens.result.${key}`, { count }), count, locale);
    }
    if (WALKOVERS.includes(reason)) {
        const side = forfeitSide || OTHER_SIDE[winner];
        return side === state.mySide ? t(`screens.result.self_${reason}`) : t(`reasons.${reason}`, { name: nameOf(state, side) });
    }
    return t(reason === "tiebreak" && winner === "draw" ? "reasons.tiebreak_draw" : `reasons.${reason}`);
}

export function endingOf(state, t, locale = "", onAir = false) {
    const { winner, reason } = state.ending;
    const outcome = outcomeFor(state, state.mySide);
    const known = !!winner && reason !== "unfinished";
    let title = "unfinished";
    if (known) {
        title = ["won", "lost", "draw"].includes(outcome) ? outcome : "winner";
    }
    const tone = { won: "won", winner: "won", lost: "lost" }[title] || "finished";
    return {
        tone,
        title: t(`screens.result.${title}`, { name: nameOf(state, winner) }),
        message: reasonOf(state, t, locale),
        moment: (known && MOMENTS[winner]) || "scene",
        celebrate: (title === "won" || (onAir && title === "winner")) && !WALKOVERS.includes(reason),
    };
}

export function rematchIsOver(state, clock, refused = "") {
    return refused === state.matchId || (!!state.rematchUntil && clock.remaining(state.rematchUntil) <= 0);
}

export function rematchOf(state, late = false) {
    const other = otherPlayer(state);
    const name = other?.name || "";
    const offer = state.rematch;
    if (!state.mySide) {
        return { main: "new" };
    }
    if (state.connection === "session_ended") {
        return { main: "new", line: "over" };
    }
    if (offer) {
        return offer.offeredBy === state.mySide
            ? { main: "waiting", name, until: offer.expiresAt }
            : { main: "accept", line: "offered", name, until: offer.expiresAt };
    }
    if (!other?.connected) {
        return { main: "new", line: WALKOVERS.includes(state.ending?.reason) ? "" : other?.left ? "left" : "lost", name };
    }
    if (late) {
        return { main: "new", line: "over" };
    }
    const { why, by } = state.rematchClosed || {};
    if (why === "declined" && by !== state.mySide) {
        return { main: "again", line: "declined", name };
    }
    if (why === "expired") {
        return { main: "again", line: by === state.mySide ? "expired" : "missed", name };
    }
    return { main: "again" };
}

export function playedSeconds(state) {
    return state.timeLimitSec ? Math.max(0, state.timeLimitSec - state.remainingSec) : 0;
}

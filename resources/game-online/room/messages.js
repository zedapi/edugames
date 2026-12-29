import { myPlayer, otherPlayer } from "./state.js";
import { watchersLine, watchersOf } from "./watchers.js";

const LAST_SECONDS = [30, 10];
const LETTERS = ["A", "B", "C", "D"];
const SPOKEN_ELSEWHERE = ["reconnecting", "next"];

function viewerNotice(state, watched) {
    if (state.screen === "lobby") {
        return state.status === "ready" ? { title: "both_ready", icon: "play" } : { title: "waiting_opponent", icon: "hourglass" };
    }
    if (watched) {
        return null;
    }
    return state.screen === "tiebreak"
        ? { title: "tiebreak", icon: "question-circle", text: "tiebreak_rule" }
        : { title: "next", icon: "hourglass" };
}

function lostText(state, now) {
    if (state.absenceMs === null || !["active", "paused"].includes(state.status)) {
        return "";
    }
    return now - state.lostAt >= state.absenceMs ? "lost_long" : "lost_soon";
}

export function attemptSpent(state) {
    return !!state.mySide && state.screen === "tiebreak" && !!state.answer && !state.answer.isCorrect;
}

export function noticeOf(state, { offersFullScreen = false, watched, now = 0 } = {}) {
    if (state.screen === "replaced") {
        return { title: "replaced", icon: "external-link", action: "take_back" };
    }
    if (state.screen === "updating") {
        return { title: "updating", icon: "refresh" };
    }
    if (state.screen === "session_ended") {
        return { title: "session_ended", icon: "refresh", text: "session_ended_text", action: "reload" };
    }
    if (state.screen === "result") {
        return null;
    }
    if (state.connection !== "online") {
        return { title: "reconnecting", icon: "refresh", text: lostText(state, now) };
    }
    if (state.screen === "paused") {
        const other = otherPlayer(state);
        return {
            title: state.away === "both" ? "paused_both" : "paused",
            icon: "hourglass",
            text: other && state.players[state.away] === other ? "paused_text" : "",
            name: state.players[state.away]?.name || "",
            until: state.pausedUntil,
        };
    }
    if (state.screen === "countdown") {
        const team = state.why !== "resume" && state.mySide;
        return {
            title: state.why === "resume" ? "resumes" : team ? `team_${team}` : "begins",
            icon: team ? "flag" : "play",
            side: team || "",
            count: state.startsAt,
            action: offersFullScreen && team && state.why === "start" ? "full_screen" : "",
        };
    }
    if (state.screen === "finished_waiting") {
        return { title: "finished", icon: "check", text: "finished_text", name: otherPlayer(state)?.name || "" };
    }
    if (!state.mySide) {
        return watched === undefined ? null : viewerNotice(state, watched);
    }
    if (state.question) {
        return null;
    }
    if (state.screen === "tiebreak") {
        return state.attemptUsed
            ? { title: "tiebreak", icon: "hourglass", text: "tiebreak_used", name: otherPlayer(state)?.name || "" }
            : { title: "tiebreak", icon: "question-circle", text: "tiebreak_rule" };
    }
    return state.nextAt ? { title: "next", icon: "hourglass" } : null;
}

export function questionLine(question, t) {
    const options = question.options.map((option, index) => `${LETTERS[index]}: ${option}`).join(", ");
    return t("screens.match.spoken_question", { question: question.text, options });
}

export function answerLine(state, t) {
    if (state.answer.isCorrect) {
        return t("screens.match.spoken_right");
    }
    if (attemptSpent(state)) {
        return [t("screens.match.spoken_miss"), t("screens.match.tiebreak_used", { name: otherPlayer(state)?.name || "" })].join(". ");
    }
    return t("screens.match.spoken_wrong", { answer: state.question?.options[state.answer.rightIndex] ?? "" });
}

export function createSpeaker({ t, announce, clock, locale = () => "", schedule = (callback, ms) => setTimeout(callback, ms), cancel = clearTimeout }) {
    let endsAt = null;
    let timers = [];
    let asked = "";
    let noticed = "";
    let turned = "";
    let hinted = false;
    let watched = 0;

    function stop() {
        timers.forEach(cancel);
        timers = [];
        endsAt = null;
    }

    function watchClock(state) {
        const next = state.status === "active" && state.connection === "online" ? state.endsAt : null;
        if (next === endsAt) {
            return;
        }
        stop();
        endsAt = next;
        if (!next) {
            return;
        }
        timers = LAST_SECONDS.map((seconds) => [seconds, clock.remaining(next) - seconds * 1000])
            .filter(([, wait]) => wait > 0)
            .map(([seconds, wait]) => schedule(() => announce.polite(t("screens.match.spoken_left", { count: seconds })), wait));
    }

    return {
        render(state, previous, { question, notice, turn = null }) {
            watchClock(state);
            const lines = [];
            const outcome = turn && turn.outcome !== "thinking" ? `${state.matchId}:${turn.seq}` : "";
            if (previous && outcome && outcome !== turned) {
                lines.push(t(`screens.watch.${turn.outcome}`, { name: turn.name }));
            }
            turned = outcome || turned;
            if (previous && state.answer && !previous.answer) {
                lines.push(answerLine(state, t));
            }
            const told = [SPOKEN_ELSEWHERE.includes(notice?.title) ? "" : notice?.title, notice?.text].filter(Boolean);
            if (previous && told.length && told.join() !== noticed) {
                lines.push(...told.map((key) => t(`screens.match.${key}`, { name: notice.name })));
            }
            noticed = told.join();
            if (!hinted && state.mySide && state.screen === "countdown") {
                hinted = true;
                lines.push(t("screens.match.spoken_keys"));
            }
            const key = question ? `${state.matchId}:${question.seq}` : "";
            if (key && key !== asked && state.mySide) {
                lines.push(questionLine(question, t));
            }
            asked = key || (state.status === "active" && notice?.title === "reconnecting" ? asked : "");
            const watchers = watchersOf(state);
            if (watchers && !watched) {
                lines.push(watchersLine(watchers, t, locale()));
            }
            watched = watchers;
            if (previous && state.ending && !previous.ending && !state.ending.replay) {
                lines.push(t("screens.match.spoken_end"));
            }
            if (lines.length) {
                announce.polite(lines.join(". "));
            }
        },
        stop,
    };
}

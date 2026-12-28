import "../arena/arena.css";
import "../css/panel.css";
import "../css/score.css";
import { createArena } from "../arena/arena.js";
import { createAnswers } from "./answer.js";
import { createQuestion } from "./question.js";
import { createScore, ropeText } from "./score.js";
import { canAnswer, otherPlayer } from "./state.js";
import { clockText, createTicker, createTimer } from "./timer.js";
import { inMatch } from "./view.js";

const PLAYING = ["countdown", "question", "hold", "paused", "finished_waiting", "tiebreak", "result"];
const TAKEN_OVER = ["replaced", "updating"];
const WITH_QUESTION = ["question", "hold", "tiebreak", "result"];
const TEAMS = { host: "blue", guest: "red" };
const NOTE_WIDTH = 790;
const NOTE_FRAME = 56;

export function noticeOf(state) {
    if (state.screen === "replaced") {
        return { title: "replaced", icon: "external-link", action: "take_back" };
    }
    if (state.screen === "updating") {
        return { title: "updating", icon: "refresh" };
    }
    if (state.screen === "result") {
        return null;
    }
    if (state.connection !== "online") {
        return { title: "reconnecting", icon: "refresh" };
    }
    if (state.screen === "paused") {
        return {
            title: state.away === "both" ? "paused_both" : "paused",
            icon: "hourglass",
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
        };
    }
    if (state.screen === "finished_waiting") {
        return { title: "finished", icon: "check", text: "finished_text", name: otherPlayer(state)?.name || "" };
    }
    if (state.question || !state.mySide) {
        return null;
    }
    if (state.screen === "tiebreak") {
        return { title: "tiebreak", icon: "question-circle", text: "tiebreak_rule" };
    }
    return state.nextAt ? { title: "next", icon: "hourglass" } : null;
}

export function createMatchView({ root, t, clock, i18n }) {
    const part = (name) => root.querySelector(`[data-${name}]`);
    const locale = () => i18n?.locale() || root.ownerDocument.documentElement.lang;
    const match = part("match");
    const notice = {
        box: part("notice-box"),
        title: part("notice-title"),
        text: part("notice-text"),
        time: part("notice-time"),
        action: part("notice-action"),
    };
    const icons = [...root.querySelectorAll("[data-notice-icon]")];
    const count = part("count");
    const wait = part("wait");
    const waitLine = part("wait-line");
    const setName = part("set-name");
    const frame = root.parentElement;
    const plates = [...root.querySelectorAll(".og-plate")];
    const arena = createArena(root.querySelector('[data-part="arena"]'));
    const score = createScore({ root, t, locale });
    const timer = createTimer({ root, clock });
    const answers = createAnswers({ root, t });
    const question = createQuestion({ root, answers });
    const noticeTicker = createTicker({ clock });
    let waitingFor = 0;
    let shown = null;

    const say = (key, params) => t(`screens.match.${key}`, params);

    function showNotice(next) {
        noticeTicker.stop();
        match.toggleAttribute("data-notice", !!next);
        notice.box.hidden = !next;
        notice.box.dataset.side = next?.side || "";
        icons.forEach((icon) => icon.toggleAttribute("hidden", icon.dataset.noticeIcon !== next?.icon));
        notice.title.textContent = next ? say(next.title, { name: next.name }) : "";
        notice.text.textContent = next?.text ? say(next.text, { name: next.name }) : "";
        notice.text.hidden = !next?.text;
        notice.action.textContent = next?.action ? say(next.action) : "";
        notice.action.hidden = !next?.action;
        notice.time.hidden = !next?.until;
        count.hidden = !next?.count;
        if (next?.until) {
            noticeTicker.run(next.until, (seconds) => {
                notice.time.textContent = clockText(seconds);
            });
        } else if (next?.count) {
            noticeTicker.run(next.count, (seconds) => {
                count.textContent = String(Math.max(1, seconds));
            });
        }
    }

    function showWait(state, hidden) {
        const until = !hidden && state.mySide && state.nextAt && !state.answer?.isCorrect ? state.nextAt : 0;
        wait.hidden = !until;
        if (until === waitingFor) {
            return;
        }
        waitingFor = until;
        waitLine.style.transition = "none";
        waitLine.style.transform = "";
        if (!until) {
            return;
        }
        const left = clock.remaining(until);
        const gone = state.waitMs > 0 ? 100 - (Math.min(left, state.waitMs) / state.waitMs) * 100 : 0;
        waitLine.style.transform = `translateX(-${gone}%)`;
        void waitLine.offsetWidth;
        waitLine.style.transition = `transform ${left}ms linear`;
        waitLine.style.transform = "translateX(-100%)";
    }

    function showArena(state, previous) {
        const sameMatch = previous && previous.matchId === state.matchId;
        arena.setLead(state.lead);
        arena.setText(ropeText(state, t, locale));
        if (previous && !sameMatch) {
            arena.reset();
            arena.setLead(state.lead);
        }
        if (!sameMatch || state.status !== "active") {
            return;
        }
        Object.entries(TEAMS).forEach(([side, team]) => {
            if ((state.players[side]?.score || 0) > (previous.players[side]?.score || 0)) {
                arena.answer(team);
            }
        });
    }

    const shows = (state) =>
        PLAYING.includes(state.screen) || (TAKEN_OVER.includes(state.screen) && inMatch(state));

    function fit() {
        question.measure();
        if (!match.clientHeight) {
            frame.style.removeProperty("--og-bar");
            return;
        }
        const [left, right] = plates.map((plate) => plate.getBoundingClientRect());
        const between = right.left - left.right >= NOTE_WIDTH;
        const lines = Math.ceil((NOTE_WIDTH - NOTE_FRAME) / (match.clientWidth - NOTE_FRAME));
        const above = between ? part("stage").getBoundingClientRect().top : left.bottom;
        frame.style.setProperty("--og-bar", `${Math.round(above + 14 + lines * 12)}px`);
    }

    const observer = new ResizeObserver(() => {
        fit();
        if (shown) {
            question.reveal();
        }
    });
    observer.observe(match);
    root.ownerDocument.fonts?.ready.then(fit);

    return {
        screens: [...PLAYING, ...TAKEN_OVER],
        shows,
        render(state, previous) {
            if (!shows(state)) {
                noticeTicker.stop();
                timer.stop();
                return;
            }
            const next = noticeOf(state);
            const asked = !next && WITH_QUESTION.includes(state.screen) ? state.question : null;
            setName.textContent = state.subjectName;
            setName.title = state.subjectName;
            score.render(state);
            timer.render(state);
            showArena(state, previous);
            answers.render(state, asked, { open: !next && canAnswer(state, clock.now()), language: state.language || locale() });
            question.render(asked, state.language || locale());
            showNotice(next);
            showWait(state, !!next && next.title !== "next");
            fit();
            if (state.answer && state.answer !== shown) {
                question.reveal();
            }
            shown = state.answer;
        },
        destroy() {
            observer.disconnect();
            noticeTicker.stop();
            timer.stop();
            arena.destroy();
        },
    };
}

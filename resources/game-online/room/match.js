import "../arena/arena.css";
import "../css/panel.css";
import "../css/score.css";
import "../css/watch.css";
import { createArena } from "../arena/arena.js";
import { createAnswers } from "./answer.js";
import { attemptSpent, createSpeaker, noticeOf } from "./messages.js";
import { createQuestion } from "./question.js";
import { createScore, ropeText } from "./score.js";
import { createFullScreenOffer, createReport, createSettings } from "./settings.js";
import { musicPlays } from "./sound.js";
import { canAnswer, otherPlayer } from "./state.js";
import { clockText, returnRefusal } from "../shared.js";
import { createTicker, createTimer } from "./timer.js";
import { inMatch } from "./view.js";
import { createFollow, missedNow } from "./watch.js";
import { createWatchers } from "./watchers.js";

const PLAYING = ["countdown", "question", "hold", "paused", "finished_waiting", "tiebreak", "result"];
const TAKEN_OVER = ["replaced", "updating", "session_ended"];
const ANSWERING = ["question", "tiebreak"];
const WITH_QUESTION = ["question", "hold", "tiebreak", "result"];
const TEAMS = { host: "blue", guest: "red" };
const NOTE_WIDTH = 790;
const NOTE_FRAME = 56;
const WINS = { host: "blue-win", guest: "red-win" };
const FIRST_ANSWERS = 3;
const PRESS_GUARD_MS = 250;
const SENDING_MS = 1500;
const KEYS = ["1", "2", "3", "4"].map((digit, index) => [`Digit${digit}`, `Numpad${digit}`, `Key${"ABCD"[index]}`]);
const OCCUPIED = 'input, select, textarea, [contenteditable="true"], [role="dialog"], [role="alertdialog"], .view-controls-panel';

export function answerKey(code) {
    return KEYS.findIndex((codes) => codes.includes(code));
}

export function createMatchView({ root, t, actions, clock, config, announce, i18n, connection, sound, openOverlay }) {
    const part = (name) => root.querySelector(`[data-${name}]`);
    const locale = () => i18n?.locale() || root.ownerDocument.documentElement.lang;
    const match = part("match");
    const viewer = match.hasAttribute("data-viewer");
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
    const spent = part("spent");
    const sending = part("sending");
    const frame = root.parentElement;
    const plates = [...root.querySelectorAll(".og-plate")];
    const arena = createArena(root.querySelector('[data-part="arena"]'));
    const score = createScore({ root, t, locale });
    const watchers = createWatchers({ sign: part("watchers"), t, locale });
    const timer = createTimer({ root, clock });
    const answers = createAnswers({ root, t });
    const question = createQuestion({ root, answers, fitOnAir: config.air?.fit });
    const noticeTicker = createTicker({ clock });
    const speaker = createSpeaker({ t, announce, clock, locale });
    const settings = createSettings({ root, frame, t, actions, clock, config, i18n, announce, connection, sound, openOverlay });
    const follow = createFollow({ root, t, onChange: () => state && api.render(state, state) });
    const report = createReport({ frame, t, actions, announce, openOverlay });
    const fullScreen = createFullScreenOffer({ target: frame });
    const panel = part("panel");
    const page = root.ownerDocument;
    let state = null;
    let waitingFor = 0;
    let shown = null;
    let visible = false;
    let playing = false;
    let askedSeq = null;
    let askedAt = 0;
    let pressedSeq = null;
    let finishTimer = null;
    let absenceTimer = null;
    let sendingTimer = null;
    let sent = "";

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
        notice.action.dataset.run = next?.action || "";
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

    function showSpent(asked) {
        const told = asked && attemptSpent(state) ? say("tiebreak_used", { name: otherPlayer(state)?.name || "" }) : "";
        match.toggleAttribute("data-told", !!told);
        if (spent && spent.textContent !== told) {
            spent.textContent = told;
            spent.hidden = !told;
            question.toTop();
        }
    }

    function showSending(asked) {
        const waits = asked && !viewer && ANSWERING.includes(state.screen) && state.chosenIndex !== null && !state.answer;
        const now = waits ? `${state.matchId}:${asked.seq}` : "";
        if (now === sent) {
            return;
        }
        sent = now;
        clearTimeout(sendingTimer);
        sending?.setAttribute("hidden", "");
        if (now) {
            sendingTimer = setTimeout(() => {
                sending.removeAttribute("hidden");
                announce.polite(say("sending"));
            }, SENDING_MS);
        }
    }

    function watchAbsence() {
        clearTimeout(absenceTimer);
        const left = state.lostAt && state.absenceMs !== null ? clock.remaining(state.lostAt + state.absenceMs) : 0;
        if (left > 0) {
            absenceTimer = setTimeout(() => api.render(state, state), left);
        }
    }

    function finishArena(state) {
        clearTimeout(finishTimer);
        if (state.ending) {
            finishTimer = setTimeout(() => arena.finish(WINS[state.ending.winner] || "scene"), clock.remaining(state.resultAt));
        } else if (state.lead && (state.players.host?.score || 0) + (state.players.guest?.score || 0) >= FIRST_ANSWERS) {
            arena.preload(state.lead > 0 ? WINS.host : WINS.guest);
        }
    }

    function showArena(state, previous) {
        const sameMatch = previous && previous.matchId === state.matchId;
        arena.setLead(state.lead);
        arena.setText(ropeText(state, t, locale));
        if (previous && !sameMatch) {
            arena.reset();
            arena.setLead(state.lead);
        }
        finishArena(state);
        if (!sameMatch) {
            return;
        }
        Object.entries(TEAMS).forEach(([side, team]) => {
            if ((state.players[side]?.score || 0) > (previous.players[side]?.score || 0)) {
                arena.answer(team);
                if (viewer || side === state.mySide) {
                    score.rise(side);
                }
            } else if (viewer && missedNow(previous.watched[side], state.watched[side])) {
                score.rise(side, "miss");
            }
        });
    }

    function makeSounds(previous) {
        sound.match(musicPlays(state, !!config.air));
        if (!previous) {
            return;
        }
        if (state.answer && !previous.answer) {
            sound.play(state.answer.isCorrect ? "right" : "wrong");
        } else if (state.screen === "countdown" && previous.screen !== "countdown" && ["start", "rematch"].includes(state.why)) {
            sound.play("start");
        }
    }

    function stepAside(next) {
        if (next !== playing) {
            playing = next;
            page.defaultView.edugamesCookieConsent?.place(next ? "away" : null);
        }
    }

    function keepFocus(covered, previous) {
        const held = page.activeElement;
        const nowhere = !held || held === page.body;
        const lost = nowhere ? !viewer : held !== panel && !!held.closest("[hidden]");
        const waited = !!previous?.answer && !previous.answer.isCorrect && !state.answer;
        if (!state.ending && (lost || (answers.box.contains(held) && (covered || waited)))) {
            panel.focus({ preventScroll: true });
        }
    }

    function choose(index) {
        if (state?.question && index < state.question.options.length && performance.now() - askedAt >= PRESS_GUARD_MS) {
            actions.answer(index);
        }
    }

    function pressKey(event) {
        const index = answerKey(event.code);
        const taken = event.repeat || event.ctrlKey || event.altKey || event.metaKey || !!event.target.closest?.(OCCUPIED);
        if (index >= 0 && !taken && !root.hidden && !state?.ending) {
            choose(index);
        }
    }

    async function runNotice() {
        if (notice.action.dataset.run === "full_screen") {
            fullScreen.accept();
            notice.action.hidden = true;
            panel.focus({ preventScroll: true });
            return;
        }
        if (notice.action.dataset.run === "reload") {
            actions.reload();
            return;
        }
        const answer = await actions.takeSeatBack();
        if (!answer.ok && state.screen === "replaced") {
            announce.note(i18n.refusalText(returnRefusal(answer)));
        }
    }

    function noticeFor(watched) {
        const offers = !!state.mySide && state.screen === "countdown" && state.why === "start" && fullScreen.wanted();
        if (state.screen !== "countdown") {
            fullScreen.passed();
        }
        return noticeOf(state, { offersFullScreen: offers, watched, now: clock.now() });
    }

    const shows = (state) =>
        PLAYING.includes(state.screen) ||
        (TAKEN_OVER.includes(state.screen) && inMatch(state)) ||
        (viewer && state.screen === "lobby");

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
        root.style.setProperty("--og-menu-top", `${Math.round(part("menu").getBoundingClientRect().bottom)}px`);
        frame.style.setProperty("--og-bar", `${Math.round(above + 14 + lines * 12)}px`);
    }

    const observer = new ResizeObserver(() => {
        fit();
        if (shown) {
            question.reveal();
        }
    });
    observer.observe(match);
    answers.buttons.forEach((button, index) => {
        button.addEventListener("pointerdown", () => {
            pressedSeq = state?.question?.seq ?? null;
        });
        button.addEventListener("click", (event) => {
            if (!event.detail || pressedSeq === state?.question?.seq) {
                choose(index);
            }
        });
    });
    answers.box.addEventListener("keydown", (event) => {
        if (event.repeat && ["Enter", " "].includes(event.key)) {
            event.preventDefault();
        }
    });
    notice.action.addEventListener("click", runNotice);
    part("leave").addEventListener("click", () => actions.leave());
    page.addEventListener("keydown", pressKey);
    page.fonts?.ready.then(fit);
    page.fonts?.addEventListener("loadingdone", fit);

    const api = {
        screens: [...PLAYING, ...TAKEN_OVER],
        shows,
        render(next, previous) {
            state = next;
            const shownNow = shows(state);
            const seen = viewer ? follow.view(state) : state;
            const current = shownNow ? noticeFor(viewer ? seen.question : undefined) : null;
            const asked = shownNow && !current && WITH_QUESTION.includes(state.screen) ? seen.question : null;
            const turn = asked && seen.turn;
            watchAbsence();
            settings.render(state, previous);
            speaker.render(state, previous, { question: asked, notice: current, turn });
            makeSounds(previous);
            stepAside(shownNow && !state.ending);
            if (!shownNow || state.ending) {
                settings.close();
            }
            if (!shownNow) {
                visible = false;
                showSending(null);
                noticeTicker.stop();
                timer.stop();
                return;
            }
            setName.textContent = state.subjectName;
            setName.title = state.subjectName;
            watchers.render(state);
            score.render(state);
            timer.render(state);
            showArena(state, previous);
            if (viewer) {
                follow.render(turn);
            }
            answers.render(seen, asked, { open: !current && canAnswer(state, clock.now()), language: state.language || locale() });
            question.render(asked, state.language || locale());
            showNotice(current);
            showSpent(asked);
            showSending(asked);
            showWait(state, !!current && current.title !== "next");
            fit();
            if (state.answer && state.answer !== shown) {
                question.reveal();
            }
            shown = state.answer;
            if ((asked?.seq ?? null) !== askedSeq) {
                askedSeq = asked?.seq ?? null;
                askedAt = performance.now();
            }
            keepFocus(!!current, visible ? previous : null);
            visible = true;
        },
        destroy() {
            page.removeEventListener("keydown", pressKey);
            page.fonts?.removeEventListener("loadingdone", fit);
            [finishTimer, absenceTimer, sendingTimer].forEach(clearTimeout);
            speaker.stop();
            settings.destroy();
            report.destroy();
            stepAside(false);
            observer.disconnect();
            noticeTicker.stop();
            timer.stop();
            arena.destroy();
        },
    };
    return api;
}

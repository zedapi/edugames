import "../arena/arena.css";
import "../css/result.css";
import { createArena } from "../arena/arena.js";
import { createResultWindow } from "../../js/lib/result-window.js";
import { endingOf, playedSeconds, rematchIsOver, rematchOf } from "./ending.js";
import { rightAnswers } from "./state.js";
import { clockText, createTicker } from "./timer.js";

const TOO_LATE = ["rematch_expired", "not_in_room", "room_not_found"];
const PRESS_GUARD_MS = 600;
const LABELS = { again: "again", waiting: "waiting", accept: "accept", new: "new_game" };
const LINES = { left: "reasons.forfeit", lost: "reasons.disconnect" };
const SIDES = ["host", "guest"];

export function createResultView({ root, t, actions, clock, config, i18n, sound }) {
    const find = (name) => root.querySelector(`[data-${name}]`);
    const locale = () => i18n?.locale() || root.ownerDocument.documentElement.lang;
    const say = (key, params) => t(`screens.result.${key}`, params);
    const element = root.querySelector(".og-result");
    const frame = root.querySelector(".game-result__window");
    const main = find("result-main");
    const label = find("main-label");
    const line = find("rematch-line");
    const lineText = find("line-text");
    const lineTime = find("line-time");
    const decline = find("decline");
    const newGame = find("new-game");
    const leave = find("result-leave");
    const report = find("report-open");
    const detail = root.querySelector("[data-result-detail]");
    const mistakes = find("mistakes");
    const template = find("mistake");
    const icons = [...root.querySelectorAll("[data-main-icon]")];
    const teams = [...root.querySelectorAll(".game-result__team")];
    const you = root.ownerDocument.createElement("span");
    const behind = root.parentElement.querySelector('[data-view="match"]');
    const arena = createArena(root.querySelector('[data-part="arena"]'));
    const ticker = createTicker({ clock });
    const layer = root.parentElement.querySelector("[data-report-dialog]");
    const resultWindow = createResultWindow(element, {
        layerAbove: () => layer && !layer.hidden,
        pressGuardMs: PRESS_GUARD_MS,
    });
    you.className = "og-result__you";
    let state = null;
    let timer = null;
    let played = "";
    let refused = "";
    let lastCall = null;
    let listed = null;
    let run = "";

    function fact(value) {
        return SIDES.map((side) => value(state.players[side])).join(" : ");
    }

    function drawMistakes() {
        const { mistakes: list } = state.ending;
        detail.hidden = !list.length;
        find("mistakes-title").textContent = say("mistakes", { count: list.length });
        detail.setAttribute("aria-label", say("mistakes", { count: list.length }));
        find("mistakes-list").replaceChildren(
            ...list.map((mistake) => {
                const item = root.ownerDocument.importNode(template.content, true);
                const part = (name) => item.querySelector(`[data-mistake-${name}]`);
                const spoken = state.language || locale();
                part("question").textContent = mistake.question;
                part("question").lang = spoken;
                part("chosen").textContent = say("your_answer", { answer: mistake.chosen });
                part("right").textContent = t("screens.match.right_answer", { answer: mistake.right });
                if (mistake.imageUrl) {
                    part("picture").src = mistake.imageUrl;
                    part("picture").hidden = false;
                }
                return item;
            }),
        );
        if (listed !== state.matchId) {
            listed = state.matchId;
            mistakes.open = false;
        }
    }

    function drawTeams() {
        const mine = SIDES.indexOf(state.mySide);
        you.textContent = t("screens.match.you");
        if (mine < 0) {
            you.remove();
        } else {
            teams[mine].append(you);
        }
        return SIDES.map((side, index) => {
            const name = state.players[side]?.name || "";
            teams[index].title = name;
            return { name, score: state.ending.scores[side] };
        });
    }

    function fit() {
        delete element.dataset.tight;
        for (let step = 1; step <= 3 && frame.scrollHeight > frame.clientHeight + 1; step += 1) {
            element.dataset.tight = step;
        }
    }

    function drawActions() {
        const over = rematchIsOver(state, clock, refused);
        const next = rematchOf(state, over);
        clearTimeout(lastCall);
        lastCall = over || !state.rematchUntil ? null : setTimeout(drawActions, clock.remaining(state.rematchUntil));
        const text = say(LABELS[next.main], { name: next.name });
        const said = next.line ? t(LINES[next.line] || `screens.result.${next.line}`, { name: next.name }) : "";
        run = next.main;
        main.setAttribute("aria-disabled", String(run === "waiting"));
        main.setAttribute("aria-label", text);
        icons.forEach((icon) => icon.toggleAttribute("hidden", icon.dataset.mainIcon !== run));
        decline.hidden = run !== "accept";
        newGame.hidden = ["accept", "new"].includes(run);
        report.hidden = !state.mySide || state.visibility !== "public";
        line.hidden = !said;
        if (lineText.textContent !== said) {
            lineText.textContent = said;
        }
        label.textContent = text;
        lineTime.textContent = "";
        ticker.stop();
        if (next.until) {
            ticker.run(next.until, (seconds) => {
                if (run === "waiting") {
                    label.textContent = `${text}, ${clockText(seconds)}`;
                } else {
                    lineTime.textContent = `, ${clockText(seconds)}`;
                }
            });
        }
        fit();
    }

    function draw() {
        const ending = endingOf(state, t, locale(), !!config?.air);
        const seconds = playedSeconds(state);
        drawMistakes();
        drawActions();
        root.querySelectorAll("[data-result-fact-item]").forEach((item) => {
            item.querySelector("dt span").textContent = say(item.dataset.resultFactItem);
        });
        return {
            tone: ending.tone,
            title: ending.title,
            message: ending.message,
            teams: drawTeams(),
            facts: {
                right: config?.air ? null : fact(rightAnswers),
                wrong: config?.air ? null : fact((player) => player?.wrong || 0),
                time: seconds ? clockText(seconds) : null,
            },
            moment: ending.moment,
            confetti: ending.celebrate && fresh(),
        };
    }

    const fresh = () => played === state.matchId && !state.ending.replay;

    function open() {
        const data = draw();
        if (resultWindow.isOpen) {
            resultWindow.update(data);
            return;
        }
        arena.reset();
        arena.finish(data.moment);
        resultWindow.open(data);
        fit();
        behind?.setAttribute("inert", "");
        if (fresh() && data.tone !== "finished") {
            sound.play(data.tone === "lost" ? "lose" : "win");
        }
    }

    function close() {
        clearTimeout(timer);
        clearTimeout(lastCall);
        timer = null;
        ticker.stop();
        if (resultWindow.isOpen) {
            resultWindow.close();
            behind?.removeAttribute("inert");
        }
    }

    async function press() {
        if (run === "new") {
            actions.newGame();
        } else if (run === "accept") {
            actions.acceptRematch();
        } else if (run === "again") {
            const answer = await actions.offerRematch();
            if (!answer.ok && TOO_LATE.includes(answer.error_code)) {
                refused = state.matchId;
                drawActions();
            }
        }
    }

    const observer = new ResizeObserver(fit);
    observer.observe(element);
    mistakes.addEventListener("toggle", fit);
    main.addEventListener("click", press);
    decline.addEventListener("click", () => actions.declineRematch());
    newGame.addEventListener("click", () => actions.newGame());
    leave.addEventListener("click", () => actions.leave());

    return {
        screens: ["result"],
        render(next) {
            state = next;
            if (["active", "paused"].includes(state.status)) {
                played = state.matchId;
            }
            if (state.screen !== "result" || !state.ending) {
                close();
                return;
            }
            clearTimeout(timer);
            const left = resultWindow.isOpen ? 0 : clock.remaining(state.resultAt);
            if (left > 0) {
                timer = setTimeout(open, left);
            } else {
                open();
            }
        },
        destroy() {
            close();
            observer.disconnect();
            arena.destroy();
        },
    };
}

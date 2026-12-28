import "../arena/arena.css";
import "../css/result.css";
import { createArena } from "../arena/arena.js";
import { createResultWindow } from "../../js/lib/result-window.js";
import { endingOf, playedSeconds, rematchOf } from "./ending.js";
import { rightAnswers } from "./state.js";
import { clockText, createTicker } from "./timer.js";

const TOO_LATE = ["rematch_expired", "not_in_room", "room_not_found"];
const PRESS_GUARD_MS = 600;
const LABELS = { again: "again", waiting: "waiting", accept: "accept", new: "new_game" };
const LINES = { left: "reasons.forfeit" };

export function createResultView({ root, t, actions, clock, i18n, sound }) {
    const find = (name) => root.querySelector(`[data-${name}]`);
    const locale = () => i18n?.locale() || root.ownerDocument.documentElement.lang;
    const say = (key, params) => t(`screens.result.${key}`, params);
    const element = root.querySelector(".og-result");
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
    const behind = root.parentElement.querySelector('[data-view="match"]');
    const arena = createArena(root.querySelector('[data-part="arena"]'));
    const ticker = createTicker({ clock });
    const layer = root.parentElement.querySelector("[data-report-dialog]");
    const resultWindow = createResultWindow(element, {
        layerAbove: () => layer && !layer.hidden,
        pressGuardMs: PRESS_GUARD_MS,
    });
    let state = null;
    let timer = null;
    let played = "";
    let over = "";
    let listed = null;
    let run = "";

    function fact(value) {
        return ["host", "guest"].map((side) => value(state.players[side])).join(" : ");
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

    function drawActions() {
        const next = rematchOf(state, over === state.matchId);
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
    }

    function draw() {
        const ending = endingOf(state, t, locale());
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
            teams: ["host", "guest"].map((side) => ({ name: state.players[side]?.name || "", score: state.ending.scores[side] })),
            facts: {
                right: fact(rightAnswers),
                wrong: fact((player) => player?.wrong || 0),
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
        behind?.setAttribute("inert", "");
        if (fresh() && state.ending.winner) {
            sound.play(data.tone === "lost" ? "lose" : "win");
        }
    }

    function close() {
        clearTimeout(timer);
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
                over = state.matchId;
                drawActions();
            }
        }
    }

    mistakes.addEventListener("toggle", () => {
        if (mistakes.open) {
            detail.scrollIntoView({ block: "start" });
        }
    });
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
            arena.destroy();
        },
    };
}

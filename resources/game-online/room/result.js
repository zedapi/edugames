import "../arena/arena.css";
import "../css/result.css";
import { createArena } from "../arena/arena.js";
import { createResultWindow } from "../../js/lib/result-window.js";
import { endingOf, playedSeconds, rematchIsOver, rematchOf } from "./ending.js";
import { rightAnswers } from "./state.js";
import { clockText } from "../shared.js";
import { createTicker } from "./timer.js";
import { createWatchers } from "./watchers.js";

const TOO_LATE = ["rematch_expired", "not_in_room", "room_not_found"];
const PRESS_GUARD_MS = 600;
const CHANGE_GUARD_MS = 250;
const LABELS = { again: "again", waiting: "waiting", accept: "accept", new: "new_game" };
const LINES = { left: "reasons.forfeit", lost: "reasons.disconnect" };
const SIDES = ["host", "guest"];
const NAME_STEPS = ["beside", "small", "rows"];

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
    const guarded = [main, decline, newGame, leave];
    const detail = root.querySelector("[data-result-detail]");
    const mistakes = find("mistakes");
    const template = find("mistake");
    const icons = [...root.querySelectorAll("[data-main-icon]")];
    const teams = [...root.querySelectorAll(".game-result__team")];
    const names = [...root.querySelectorAll(".game-result__team-name")];
    const you = root.ownerDocument.createElement("span");
    const behind = root.parentElement.querySelector('[data-view="match"]');
    const sign = find("watchers");
    const watchers = createWatchers({ sign, t, locale });
    const arena = createArena(root.querySelector('[data-part="arena"]'));
    const ticker = createTicker({ clock });
    const layer = root.parentElement.querySelector("[data-report-dialog]");
    const resultWindow = createResultWindow(element, {
        layerAbove: () => layer && !layer.hidden,
        pressGuardMs: PRESS_GUARD_MS,
    });
    you.className = "og-result__you";
    root.querySelector(".game-result__art").after(sign);
    let state = null;
    let timer = null;
    let played = "";
    let refused = "";
    let lastCall = null;
    let listed = null;
    let run = "";
    let guardTimer = null;

    function fact(value) {
        return SIDES.map((side) => value(state.players[side])).join(" : ");
    }

    function drawMistakes() {
        const { mistakes: list } = state.ending;
        const count = list.filter((mistake) => !mistake.deciding).length;
        const heading = count ? say("mistakes", { count }) : t("screens.match.tiebreak");
        detail.hidden = !list.length;
        find("mistakes-title").textContent = heading;
        detail.setAttribute("aria-label", heading);
        find("mistakes-list").replaceChildren(
            ...list.map((mistake) => {
                const item = root.ownerDocument.importNode(template.content, true);
                const part = (name) => item.querySelector(`[data-mistake-${name}]`);
                const spoken = state.language || locale();
                part("deciding").hidden = !mistake.deciding || !count;
                part("deciding").textContent = t("screens.match.tiebreak");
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

    const cut = (node) => node.scrollHeight > node.clientHeight + 1 || node.scrollWidth > node.clientWidth + 1;

    function fitNames() {
        delete element.dataset.names;
        for (let step = 0; step < NAME_STEPS.length && !config?.air; step += 1) {
            element.dataset.names = NAME_STEPS[step];
            if (!names.some(cut)) {
                return;
            }
        }
    }

    function fit() {
        delete element.dataset.tight;
        fitNames();
        for (let step = 1; step <= 3 && frame.scrollHeight > frame.clientHeight; step += 1) {
            element.dataset.tight = step;
        }
    }

    function unguard() {
        guarded.forEach((button) => button.removeAttribute("aria-disabled"));
        if (run === "waiting") {
            main.setAttribute("aria-disabled", "true");
        }
    }

    function drawActions() {
        const over = rematchIsOver(state, clock, refused);
        const next = rematchOf(state, over);
        clearTimeout(lastCall);
        lastCall = over || !state.rematchUntil ? null : setTimeout(drawActions, clock.remaining(state.rematchUntil));
        const text = say(LABELS[next.main], { name: next.name });
        const said = next.line ? t(LINES[next.line] || `screens.result.${next.line}`, { name: next.name }) : "";
        if (run !== next.main) {
            const changed = !!run;
            run = next.main;
            clearTimeout(guardTimer);
            if (changed) {
                guarded.forEach((button) => button.setAttribute("aria-disabled", "true"));
                guardTimer = setTimeout(unguard, CHANGE_GUARD_MS);
            } else {
                unguard();
            }
        }
        main.dataset.run = run;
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
        watchers.render(state);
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

    function startAnew() {
        return config?.isAuthenticated ? actions.newGame() : actions.leave();
    }

    function steady(act) {
        return ({ currentTarget }) => {
            if (currentTarget.getAttribute("aria-disabled") !== "true") {
                act();
            }
        };
    }

    async function press() {
        if (run === "new") {
            startAnew();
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
    main.addEventListener("click", steady(press));
    decline.addEventListener("click", steady(() => actions.declineRematch()));
    newGame.addEventListener("click", steady(startAnew));
    leave.addEventListener("click", steady(() => actions.leave()));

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
            clearTimeout(guardTimer);
            observer.disconnect();
            arena.destroy();
        },
    };
}

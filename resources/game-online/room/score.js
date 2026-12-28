import { stepsAhead } from "./state.js";
import { choosePlural } from "../../js/lib/plural-choice.js";

const TEAMS = { host: "blue", guest: "red" };

export function createScore({ root, t, locale }) {
    const plates = Object.keys(TEAMS).map((side) => {
        const plate = root.querySelector(`.og-plate[data-side="${side}"]`);
        const part = (name) => plate.querySelector(`[data-${name}]`);
        return {
            side,
            score: part("score"),
            tag: part("tag"),
            name: part("name"),
            role: part("role"),
            ahead: part("ahead"),
            steps: [...plate.querySelectorAll("[data-step]")],
        };
    });

    return {
        render(state) {
            plates.forEach((plate) => {
                const player = state.players[plate.side];
                const mine = plate.side === state.mySide;
                const ahead = stepsAhead(state, plate.side);
                const role = !state.mySide ? TEAMS[plate.side] : mine ? "you" : "opponent";
                plate.score.textContent = String(player?.score || 0);
                plate.name.textContent = player?.name || "";
                plate.name.title = player?.name || "";
                plate.role.textContent = t(`screens.match.${role}`);
                plate.tag.textContent = t("screens.match.you");
                plate.tag.hidden = !mine;
                plate.ahead.textContent = ahead ? choosePlural(t("screens.match.ahead", { count: ahead }), ahead, locale()) : "";
                plate.steps.forEach((step, index) => step.toggleAttribute("data-on", index < ahead));
            });
        },
    };
}

export function ropeText(state, t, locale) {
    if (!state.lead) {
        return t("screens.match.arena_even");
    }
    const count = Math.abs(state.lead);
    return choosePlural(t(`screens.match.arena_${state.lead > 0 ? "blue" : "red"}`, { count }), count, locale());
}

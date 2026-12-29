import { choosePlural } from "../../js/lib/plural-choice.js";
import { inMatch } from "./view.js";

const MOST_SHOWN = 99;

export function watchersOf(state) {
    return state.mySide && inMatch(state) ? state.spectatorCount : 0;
}

export function watchersLine(count, t, locale) {
    return choosePlural(t("screens.match.watchers", { count }), count, locale);
}

export function createWatchers({ sign, t, locale }) {
    const number = sign.querySelector("[data-watchers-count]");

    return {
        render(state) {
            const count = watchersOf(state);
            const line = count ? watchersLine(count, t, locale()) : "";
            sign.hidden = !count;
            sign.title = line;
            sign.setAttribute("aria-label", line);
            number.textContent = count > MOST_SHOWN ? `${MOST_SHOWN}+` : String(count);
        },
    };
}

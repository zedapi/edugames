const SIDES = ["host", "guest"];
const NAME_PLACE = "\u0000";

export function watchedSide(state, follow = "auto") {
    return SIDES.includes(follow) ? follow : state.watched.activeSide;
}

export function watchedView(state, follow) {
    const side = watchedSide(state, follow);
    const entry = state.watched[side];
    if (!entry) {
        return { question: null, chosenIndex: null, answer: null, turn: null };
    }
    const seq = `${side}:${entry.seq}`;
    const known = entry.answered && entry.correctIndex >= 0;
    return {
        question: { ...entry, seq },
        chosenIndex: null,
        answer: known ? { chosenIndex: entry.selectedIndex, rightIndex: entry.correctIndex, isCorrect: entry.isCorrect } : null,
        turn: {
            side,
            seq,
            name: entry.playerName || state.players[side]?.name || "",
            outcome: entry.answered ? (entry.isCorrect ? "right" : "wrong") : "thinking",
        },
    };
}

export function missedNow(before, now) {
    return !!now?.answered && !now.isCorrect && !(before?.answered && before.seq === now.seq);
}

export function createFollow({ root, t, onChange }) {
    const choices = [...root.querySelectorAll("[data-follow]")];
    const line = root.querySelector("[data-turn]");
    const text = root.querySelector("[data-turn-text]");
    const name = root.ownerDocument.createElement("bdi");
    name.className = "og-turn__name";
    const chosen = () => choices.find((choice) => choice.checked)?.value || "auto";

    choices.forEach((choice) => choice.addEventListener("change", () => onChange()));

    return {
        view: (state) => watchedView(state, chosen()),
        render(turn) {
            line.hidden = !turn;
            line.dataset.side = turn?.side || "";
            line.dataset.outcome = turn?.outcome || "";
            name.textContent = turn?.name || "";
            const [before, after] = turn ? t(`screens.watch.${turn.outcome}`, { name: NAME_PLACE }).split(NAME_PLACE) : ["", ""];
            text.replaceChildren(before, name, after);
        },
    };
}

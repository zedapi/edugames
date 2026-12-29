export function markOf(index, { chosenIndex, answer }) {
    if (!answer) {
        return index === chosenIndex ? "chosen" : "";
    }
    if (index === answer.rightIndex) {
        return "right";
    }
    return index === answer.chosenIndex ? "wrong" : "pale";
}

export function createAnswers({ root, t }) {
    const box = root.querySelector("[data-answers]");
    const verdict = root.querySelector("[data-verdict]");
    const buttons = [...box.querySelectorAll("[data-answer]")];
    const texts = buttons.map((button) => button.querySelector("[data-answer-text]"));

    return {
        box,
        buttons,
        render(state, question, { open, language }) {
            const options = question?.options || [];
            box.lang = language;
            buttons.forEach((button, index) => {
                const mark = question ? markOf(index, state) : "";
                button.hidden = question ? index >= options.length : false;
                button.dataset.mark = mark;
                if (button.tagName === "BUTTON") {
                    button.setAttribute("aria-disabled", String(!open));
                }
                if (texts[index].textContent !== (options[index] ?? "")) {
                    texts[index].textContent = options[index] ?? "";
                }
            });
            const missed = question && state.answer && !state.answer.isCorrect && state.answer.rightIndex >= 0;
            verdict.textContent = missed ? t("screens.match.right_answer", { answer: options[state.answer.rightIndex] ?? "" }) : "";
        },
        brokenWords() {
            box.toggleAttribute("data-measure", true);
            const broken = texts.some((text, index) => !buttons[index].hidden && text.scrollWidth > text.clientWidth + 1);
            box.toggleAttribute("data-measure", false);
            return broken;
        },
        showVerdict(room, above = false) {
            verdict.hidden = !verdict.textContent;
            verdict.toggleAttribute("data-above", above);
            if (!verdict.hidden && verdict.offsetHeight + 10 > room) {
                verdict.hidden = true;
            }
        },
        reveal(scroller) {
            const right = buttons.find((button) => button.dataset.mark === "right");
            if (!right || !scroller) {
                return;
            }
            scroller.scrollTop = 0;
            const below = right.getBoundingClientRect().bottom - scroller.getBoundingClientRect().bottom;
            if (below > 0) {
                scroller.scrollTop = below + 8;
            }
        },
    };
}

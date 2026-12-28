const LAST_SECONDS = [30, 10];
const LETTERS = ["A", "B", "C", "D"];
const SPOKEN_ELSEWHERE = ["reconnecting", "next"];

export function questionLine(question, t) {
    const options = question.options.map((option, index) => `${LETTERS[index]}: ${option}`).join(", ");
    return t("screens.match.spoken_question", { question: question.text, options });
}

export function answerLine(state, t) {
    if (state.answer.isCorrect) {
        return t("screens.match.spoken_right");
    }
    return t("screens.match.spoken_wrong", { answer: state.question?.options[state.answer.rightIndex] ?? "" });
}

export function createSpeaker({ t, announce, clock, schedule = (callback, ms) => setTimeout(callback, ms), cancel = clearTimeout }) {
    let endsAt = null;
    let timers = [];
    let asked = "";
    let noticed = "";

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
        render(state, previous, { question, notice }) {
            watchClock(state);
            const lines = [];
            if (previous && state.answer && !previous.answer) {
                lines.push(answerLine(state, t));
            }
            const title = notice && !SPOKEN_ELSEWHERE.includes(notice.title) ? notice.title : "";
            if (previous && title && title !== noticed) {
                lines.push(...[notice.title, notice.text].filter(Boolean).map((key) => t(`screens.match.${key}`, { name: notice.name })));
            }
            noticed = title;
            const key = question ? `${state.matchId}:${question.seq}` : "";
            if (key && key !== asked && state.mySide) {
                lines.push(questionLine(question, t));
            }
            asked = key || (state.status === "active" && notice?.title === "reconnecting" ? asked : "");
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

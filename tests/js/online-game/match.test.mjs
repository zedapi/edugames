import { test } from "node:test";
import assert from "node:assert/strict";
import { answerLine, createSpeaker, questionLine } from "../../../resources/game-online/room/messages.js";
import { rowsFor, watchUrl } from "../../../resources/game-online/room/settings.js";

const t = (key, params = {}) => [key.split(".").at(-1), ...Object.values(params)].join("|");
const question = { seq: 1, text: "2 + 2 = ?", options: ["4", "5", "6"] };

test("X-03: a question is read with its options, an answer with the right one", () => {
    assert.equal(questionLine(question, t), "spoken_question|2 + 2 = ?|A: 4, B: 5, C: 6");
    assert.equal(answerLine({ answer: { isCorrect: true } }, t), "spoken_right");
    assert.equal(answerLine({ answer: { isCorrect: false, rightIndex: 2 }, question }, t), "spoken_wrong|6");
});

function speaker(remaining) {
    const lines = [];
    const timers = [];
    const made = createSpeaker({
        t,
        announce: { polite: (line) => lines.push(line) },
        clock: { remaining: (at) => at - remaining.now },
        schedule: (callback, wait) => timers.push({ callback, wait, live: true }) - 1,
        cancel: (index) => (timers[index].live = false),
    });
    return { made, lines, live: () => timers.filter((timer) => timer.live) };
}

const base = { status: "active", connection: "online", mySide: "host", matchId: "m1", endsAt: 180000, answer: null, ending: null };

test("X-03: 30 and 10 seconds are told once, and never for a clock that stands", () => {
    const { made, lines, live } = speaker({ now: 0 });
    made.render(base, null, { question: null, notice: null });
    assert.deepEqual(live().map(({ wait }) => wait), [150000, 170000]);
    live().forEach(({ callback }) => callback());
    assert.deepEqual(lines, ["spoken_left|30", "spoken_left|10"]);
    made.render({ ...base, status: "paused", endsAt: null }, base, { question: null, notice: null });
    assert.equal(live().length, 0);
});

test("X-03: a question that comes back with every state is told once", () => {
    const { made, lines } = speaker({ now: 0 });
    made.render(base, base, { question, notice: null });
    made.render({ ...base, lead: 1 }, base, { question, notice: null });
    made.render({ ...base, lead: 2 }, base, { question: { ...question, seq: 2 }, notice: null });
    assert.equal(lines.length, 2);
    made.render({ ...base, mySide: "" }, base, { question: { ...question, seq: 3 }, notice: null });
    assert.equal(lines.length, 2);
});

test("X-03: the own lost connection is left to the assertive region", () => {
    const { made, lines } = speaker({ now: 0 });
    made.render(base, base, { question: null, notice: { title: "reconnecting" } });
    assert.deepEqual(lines, []);
    made.render(base, base, { question: null, notice: { title: "paused", name: "Malika" } });
    made.render(base, base, { question: null, notice: { title: "paused", name: "Malika" } });
    assert.deepEqual(lines, ["paused|Malika"]);
});

test("U-23: the card shows only the rows that this reader can use", () => {
    const shown = (state, page) => Object.entries(rowsFor(state, page)).filter(([, on]) => on).map(([name]) => name);
    const page = { fullScreen: true, languages: 5 };
    assert.deepEqual(shown({ mySide: "host", status: "active", visibility: "public", voiceAllowed: true }, page), ["sound", "full_screen", "music", "language", "voice", "watch", "report"]);
    assert.deepEqual(shown({ mySide: "host", status: "finished", visibility: "private" }, page), ["sound", "full_screen", "music", "language"]);
    assert.deepEqual(shown({ mySide: "", status: "active", visibility: "public", voiceAllowed: true }, page), ["sound", "full_screen", "music", "language"]);
    assert.deepEqual(shown({ mySide: "host", status: "paused" }, {}), ["sound", "music", "watch"]);
});

test("the link for watching keeps the address of the page and carries the token", () => {
    assert.equal(watchUrl("/uz/games/online/watch", "a.b-c", "https://edugames.uz/uz/games/online/1"), "https://edugames.uz/uz/games/online/watch?token=a.b-c");
});

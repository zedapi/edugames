import { test } from "node:test";
import assert from "node:assert/strict";
import { answerLine, createSpeaker, noticeOf, questionLine } from "../../../resources/game-online/room/messages.js";
import { rowsFor, watchUrl } from "../../../resources/game-online/room/settings.js";
import { canAnswer, initialState, reduce } from "../../../resources/game-online/room/state.js";
import { matchSeconds } from "../../../resources/game-online/room/timer.js";

const t = (key, params = {}) => [key.split(".").at(-1), ...Object.values(params).filter((value) => value !== undefined)].join("|");
const question = { seq: 1, text: "2 + 2 = ?", options: ["4", "5", "6"] };

test("X-03: a question is read with its options, an answer with the right one", () => {
    assert.equal(questionLine(question, t), "spoken_question|2 + 2 = ?|A: 4, B: 5, C: 6");
    assert.equal(answerLine({ answer: { isCorrect: true } }, t), "spoken_right");
    assert.equal(answerLine({ answer: { isCorrect: false, rightIndex: 2 }, question }, t), "spoken_wrong|6");
});

function speaker(remaining, options = {}) {
    const lines = [];
    const timers = [];
    const made = createSpeaker({
        t,
        ...options,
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

test("SEC-15: the first viewer is told once, beside what else is said, and only to a player in a match", () => {
    const words = (key, { count } = {}) => (key.endsWith(".watchers") ? `${count} one|${count} few|${count} many` : t(key));
    const { made, lines } = speaker({ now: 0 }, { t: words, locale: () => "ru" });
    let last = null;
    const show = (change, given = null) => {
        const next = { ...base, spectatorCount: 0, ...change };
        made.render(next, last, { question: given, notice: null });
        last = next;
        return lines.splice(0);
    };

    assert.deepEqual(show({}), []);
    assert.deepEqual(show({ status: "ready", spectatorCount: 1 }), []);
    assert.deepEqual(show({ status: "", spectatorCount: 1 }), []);
    assert.deepEqual(show({ spectatorCount: 2 }, question), ["spoken_question. 2 few"]);
    assert.deepEqual(show({ spectatorCount: 1 }, question), []);
    assert.deepEqual(show({ status: "paused", spectatorCount: 5 }), []);
    assert.deepEqual(show({ status: "finished", spectatorCount: 5 }), []);
    assert.deepEqual(show({}), []);
    assert.deepEqual(show({ status: "finished", spectatorCount: 21 }), ["21 one"]);
    assert.deepEqual(show({ mySide: "" }), []);
    assert.deepEqual(show({ mySide: "", spectatorCount: 3 }), []);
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

const seat = (over = {}) => ({ name: "Aziza", score: 1, connected: true, nextAt: null, ...over });
const room = (status, phase, over = {}) => ({
    code: "627248", status, phase, matchId: "m1", players: { host: seat(), guest: seat({ name: "Bekzod", away: status === "paused" }) },
    startsAt: null, endsAt: 90000, remainingSec: 60, timeLimitSec: 180, ...over,
});
const follow = (state, ...events) => events.reduce((next, [type, payload]) => reduce(next, { type, payload, at: 1000 }), state);
const playing = (side = "host") => follow(initialState({ mySide: side }), ["connection", { status: "online" }], ["room:state", room("active", "play")]);

test("G-06: the notice of the deciding question follows the word of the server, also for a page that has just opened", () => {
    const deciding = (over) => follow(playing(), ["room:state", room("active", "tiebreak", over)]);
    const drawn = (state) => [noticeOf(state).title, noticeOf(state).text, noticeOf(state).name];

    assert.deepEqual(drawn(deciding({ attemptUsed: false })), ["tiebreak", "tiebreak_rule", undefined]);
    assert.deepEqual(drawn(deciding({})), ["tiebreak", "tiebreak_rule", undefined]);
    assert.deepEqual(drawn(deciding({ attemptUsed: true })), ["tiebreak", "tiebreak_used", "Bekzod"]);

    const spent = follow(deciding({ attemptUsed: true }), ["match:countdown", { why: "tiebreak", startsAt: 5000, matchId: "m1" }]);
    assert.equal(noticeOf(spent).text, "tiebreak_used");
    assert.equal(follow(spent, ["match:countdown", { why: "rematch", startsAt: 9000, matchId: "m2" }]).attemptUsed, false);
});

test("CR-04: a clock that stands shows the seconds of the server, also when none are left", () => {
    const standing = (status, phase, remainingSec) => matchSeconds(follow(playing(), ["room:state", room(status, phase, { endsAt: null, remainingSec })]), 40000);

    assert.equal(matchSeconds(playing(), 40000), 50);
    assert.equal(standing("ready", null, 180), 180);
    assert.equal(standing("active", "countdown", 180), 180);
    assert.equal(standing("paused", null, 50), 50);
    assert.equal(standing("paused", null, 0), 0);
    assert.equal(standing("finished", null, 0), 0);
});

test("S-08: the same question after a pause is a new one, without the old choice, and is told again", () => {
    const asked = (seq) => ["game:question", { side: "host", seq, matchId: "m1", question: "2 + 2 = ?", options: ["5", "4", "6"] }];
    const before = follow(playing(), asked(4), ["answer:chosen", { optionIndex: 1 }]);
    const pause = follow(before, ["room:state", room("paused", null)]);
    const late = follow(pause, ["answer:failed", { seq: 4 }]);
    const resumed = follow(late, ["match:countdown", { why: "resume", startsAt: 2000, matchId: "m1" }], ["room:state", room("active", "play")], asked(5));

    assert.equal(before.chosenIndex, 1);
    assert.equal(pause.question, null);
    assert.deepEqual([resumed.question.seq, resumed.question.options, resumed.chosenIndex, resumed.answer], [5, ["5", "4", "6"], null, null]);
    assert.equal(canAnswer(resumed, 3000), true);

    const { made, lines } = speaker({ now: 0 });
    made.render(before, before, { question: before.question, notice: null });
    made.render(pause, before, { question: null, notice: noticeOf(pause) });
    made.render(resumed, pause, { question: resumed.question, notice: null });
    assert.deepEqual(lines.filter((line) => line.startsWith("spoken_question")).length, 2);
});

test("UI-03: a wrong answer to the deciding question is told with the sentence for it, and never ends in a colon", () => {
    const asked = ["game:question", { side: "host", seq: 7, matchId: "m1", question: "5 + 6 = ?", options: ["12", "11"] }];
    const wrong = ["game:answer:self", { seq: 7, selectedIndex: 0, correctIndex: -1, isCorrect: false, nextAt: null, waitMs: 0, matchId: "m1" }];
    const deciding = follow(playing(), ["room:state", room("active", "tiebreak")], asked);
    const spent = follow(deciding, wrong);

    assert.equal(answerLine(spent, t), "spoken_miss. tiebreak_used|Bekzod");
    assert.equal(answerLine(follow(playing(), asked, ["game:answer:self", { ...wrong[1], correctIndex: 1 }]), t), "spoken_wrong|11");
});

test("UI-03: a second drop that uses up the attempt is told although the title is the same", () => {
    const { made, lines } = speaker({ now: 0 });
    const title = { title: "tiebreak", name: "Bekzod" };
    made.render(base, base, { question: null, notice: { ...title, text: "tiebreak_rule" } });
    made.render(base, base, { question: null, notice: { ...title, text: "tiebreak_used" } });
    assert.deepEqual(lines, ["tiebreak|Bekzod. tiebreak_rule|Bekzod", "tiebreak|Bekzod. tiebreak_used|Bekzod"]);
});

const cut = (state, at = 1000) => reduce(state, { type: "connection", payload: { status: "reconnecting" }, at });
const told = (state, now = 1000) => noticeOf(state, { now }).text;
const seats = (host = {}, guest = {}) => ({ players: { host: seat(host), guest: seat({ name: "Bekzod", ...guest }) } });

const running = (over = {}, phase = "play", status = "active") =>
    follow(playing(), ["room:state", room(status, phase, { absenceMs: 45000, ...over })]);

test("UI-05: the own lost connection names what it costs, only while the server says it costs something", () => {
    assert.equal(told(cut(running())), "lost_soon");
    assert.equal(told(cut(running({}, null, "paused"))), "lost_soon");
    assert.equal(told(cut(running({ absenceMs: null }))), "");
    assert.equal(told(cut(running({ absenceMs: null })), 999999), "");
    assert.equal(told(cut(running({ absenceMs: undefined }))), "");
    assert.equal(told(cut(running({ ...seats({ exhausted: true }) }))), "lost_soon");
    assert.equal(told(cut(follow(initialState({ mySide: "host" }), ["room:state", room("ready", null, { absenceMs: 45000 })]))), "");
});

test("UI-05: after the time the server gave, the match may be over, counted from the first moment of the loss", () => {
    const lost = cut(running({ absenceMs: 12000 }), 1000);
    const again = reduce(lost, { type: "connection", payload: { status: "connecting" }, at: 9000 });

    assert.equal(told(again, 12999), "lost_soon");
    assert.equal(told(again, 13000), "lost_long");
    assert.equal(told(cut(running({ absenceMs: 0 })), 1000), "lost_long");

    const back = reduce(again, { type: "connection", payload: { status: "online" }, at: 90000 });
    assert.equal(back.lostAt, null);
    assert.equal(told(cut(back, 95000), 95000), "lost_soon");
});

test("UI-05: who waits reads what happens without a return, but not when both are gone and not as a viewer", () => {
    const paused = (state, over) => told(follow(state, ["room:state", room("paused", null, { pausedUntil: 40000, ...over })]));

    assert.equal(paused(playing(), seats({}, { away: true })), "paused_text");
    assert.equal(paused(playing("guest"), seats({ away: true })), "paused_text");
    assert.equal(paused(playing(), seats({ away: true })), "");
    assert.equal(paused(playing(), seats({ away: true }, { away: true })), "");
    assert.equal(paused(follow(initialState(), ["connection", { status: "online" }]), seats({}, { away: true })), "");
});

test("UI-05: the second line of the lost connection is spoken, the first is left to the assertive region", () => {
    const { made, lines } = speaker({ now: 0 });
    const lost = (text) => ({ question: null, notice: { title: "reconnecting", text } });
    made.render(base, base, lost("lost_soon"));
    made.render(base, base, lost("lost_soon"));
    made.render(base, base, lost("lost_long"));
    assert.deepEqual(lines, ["lost_soon", "lost_long"]);
});

test("UI-22: the keys are told once, at the first countdown, and to a player only", () => {
    const { made, lines } = speaker({ now: 0 });
    const counting = { ...base, screen: "countdown" };
    const notice = { question: null, notice: { title: "team_host" } };
    made.render({ ...counting, mySide: "" }, base, { question: null, notice: { title: "begins" } });
    made.render(counting, base, notice);
    made.render(base, counting, { question: null, notice: null });
    made.render(counting, base, notice);
    assert.deepEqual(lines, ["begins", "team_host. spoken_keys", "team_host"]);
});

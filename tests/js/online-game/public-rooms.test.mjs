import { test } from "node:test";
import assert from "node:assert/strict";
import { createPublicRooms } from "../../../resources/game-online/lobby/public-rooms.js";
import { fakeNode } from "./fake-dom.mjs";

const flush = () => new Promise((resolve) => setImmediate(resolve));
const room = (code, language) => ({ code, language, hostName: code, mode: "subject", subjectName: "", timeLimitSec: 60 });

async function opened() {
    const parts = new Map();
    const language = Object.assign(fakeNode(), { dataset: { publicFilter: "language" }, value: "" });
    const states = ["loading", "empty", "none", "offline", "public_disabled"].map((name) => Object.assign(fakeNode(), { dataset: { publicState: name }, hidden: true }));
    const list = { rooms: [], replaceChildren: (...nodes) => (list.rooms = nodes.map((node) => node.querySelector("[data-public-host]").textContent)) };
    const section = {
        querySelector(selector) {
            if (selector === "[data-public-list]") {
                return list;
            }
            if (selector === "[data-public-card]") {
                return { content: { firstElementChild: { cloneNode: () => fakeNode() } } };
            }
            if (!parts.has(selector)) {
                parts.set(selector, fakeNode());
            }
            return parts.get(selector);
        },
        querySelectorAll: (selector) => (selector === "[data-public-filter]" ? [language] : states),
    };
    const asked = [];
    let status = null;
    createPublicRooms({
        section,
        roomUrl: (code) => `/${code}`,
        connection: {
            on() {},
            onStatus: (listener) => (status = listener),
            connect: async () => ({ ok: true }),
            request: (type, payload) => new Promise((resolve) => asked.push({ type, payload, resolve })),
        },
    });
    status("online");
    return {
        asked,
        list,
        more: section.querySelector("[data-public-more]"),
        shown: () => states.filter((node) => !node.hidden).map((node) => node.dataset.publicState),
        choose(value) {
            language.value = value;
            language.fire("change");
        },
        async answer(index, given) {
            asked[index].resolve(given);
            await flush();
        },
    };
}

test("CR-14: the list of the last filter takes no answer of an earlier one", async () => {
    const view = await opened();
    view.choose("uz");
    view.choose("ru");
    assert.deepEqual(view.asked.map(({ payload }) => payload.filters.language), ["", "uz", "ru"]);

    await view.answer(2, { ok: true, rooms: [room("300000", "ru")], cursor: "next", total: 7 });
    await view.answer(1, { ok: true, rooms: [room("200000", "uz")], cursor: "", total: 1 });
    await view.answer(0, { ok: false, error_code: "timeout" });
    assert.deepEqual([view.list.rooms, view.more.hidden, view.shown()], [["300000"], false, []]);

    view.more.fire("click");
    view.choose("uz");
    await view.answer(4, { ok: true, rooms: [room("200000", "uz")], cursor: "", total: 1 });
    await view.answer(3, { ok: true, rooms: [room("300001", "ru")], cursor: "late", total: 7 });
    assert.deepEqual([view.list.rooms, view.more.hidden], [["200000"], true]);
});

test("the next page of the same filter is added to the list", async () => {
    const view = await opened();
    await view.answer(0, { ok: true, rooms: [room("100000", "uz")], cursor: "next", total: 7 });
    view.more.fire("click");
    assert.deepEqual([view.asked[1].type, view.asked[1].payload.cursor], ["lobby:page", "next"]);
    await view.answer(1, { ok: true, rooms: [room("100001", "uz")], cursor: "", total: 7 });
    assert.deepEqual([view.list.rooms, view.more.hidden], [["100000", "100001"], true]);
});

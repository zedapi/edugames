import test from "node:test";
import assert from "node:assert/strict";

import { createI18n } from "../../resources/game-online/i18n.js";
import { createJoinView } from "../../resources/game-online/lobby/join.js";
import { initialState, reduce } from "../../resources/game-online/room/state.js";
import { fakeNode } from "./online-game/fake-dom.mjs";

const i18n = createI18n({
    messages: { errors: { name_not_allowed: "<b>Another name</b>", server_error: "General text" } },
});

async function refusedJoin(screen, refusal) {
    const root = fakeNode();
    let state = reduce(initialState(), {
        type: "room:resolve",
        payload: { ok: true, code: "111111", visibility: "private", hostName: "Anvar" },
        at: 1,
    });
    const taken = [];
    const view = createJoinView({
        root,
        t: i18n.t,
        i18n,
        config: {},
        announce: { polite() {} },
        routing: { screen, code: "111111" },
        actions: {
            async join() {
                taken.push("join");
                state = reduce(state, { type: "room:join", payload: { ok: false, ...refusal }, at: 1 });
                view.render(state, state);
            },
            async takeInvite() {
                taken.push("takeInvite");
                state = reduce(state, { type: "room:joinByInvite", payload: { ok: false, ...refusal }, at: 1 });
                view.render(state, state);
            },
        },
    });
    view.render(state, null);
    root.querySelector("#onlineJoinName").value = "Malika";
    root.querySelector("[data-join-form]").fire("submit");
    await new Promise((resolve) => setImmediate(resolve));
    const shown = ["[data-join-error]", "[data-join-title]"].map((selector) => root.querySelector(selector));
    return { taken, error: shown[0].hidden ? "" : shown[0].textContent, title: shown[1].textContent };
}

for (const [screen, call] of [["room", "join"], ["invite", "takeInvite"]]) {
    test(`a refused join by ${screen === "room" ? "code" : "invite"} shows the translated reason as text`, async () => {
        const answer = await refusedJoin(screen, { error_code: "name_not_allowed" });
        assert.deepEqual(answer.taken, [call]);
        assert.equal(answer.error, "<b>Another name</b>");
    });

    test(`a refused join by ${screen === "room" ? "code" : "invite"} without a known reason shows the general text`, async () => {
        const answer = await refusedJoin(screen, { error_code: "something_new" });
        assert.equal(answer.title, "General text");
    });
}

test("CR-06: the reason is said while the card stays, and is not said beside the card that names it", async () => {
    const returned = async (error_code) => {
        const root = fakeNode();
        const said = [];
        const texts = createI18n({ messages: { errors: { rate_limited: "Too fast", timeout: "No answer", offline: "Goes on by itself", room_not_found: "Room closed" } } });
        let state = [["room:you", { side: "host", code: "111111" }], ["room:state", { code: "111111", status: "waiting", players: {} }], ["seat:replaced", {}]]
            .reduce((next, [type, payload]) => reduce(next, { type, payload, at: 1 }), initialState());
        const view = createJoinView({
            root, t: texts.t, i18n: texts, config: {}, routing: { screen: "room", code: "111111" },
            announce: { polite() {}, note: (line) => said.push(line) },
            actions: {
                async takeSeatBack() {
                    const answer = { ok: false, error_code };
                    state = reduce(state, { type: "room:return", payload: answer, at: 1 });
                    view.render(state, state);
                    return answer;
                },
            },
        });
        view.render(state, null);
        root.querySelector("[data-join-primary]").fire("click");
        await new Promise((resolve) => setImmediate(resolve));
        return [state.screen, root.querySelector("[data-join-title]").textContent, root.querySelector("[data-join-primary]").disabled, ...said];
    };
    const card = "screens.join.replaced";

    assert.deepEqual(await returned("rate_limited"), ["replaced", card, false, "Too fast"]);
    assert.deepEqual(await returned("offline"), ["replaced", card, false, "No answer"]);
    assert.deepEqual(await returned("room_not_found"), ["refused", "Room closed", false]);
});

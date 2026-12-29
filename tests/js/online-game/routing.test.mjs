import { test } from "node:test";
import assert from "node:assert/strict";
import { createBackGuard, createRouting, inLocale, readAddress } from "../../../resources/game-online/routing.js";
import { createStorage } from "./fakes.mjs";

const config = {
    screen: "room",
    roomCode: "627248",
    inviteToken: "",
    entryUrl: "https://edugames.test/uz/games/online",
    roomUrlTemplate: "https://edugames.test/uz/games/online/__CODE__",
    loginUrl: "https://edugames.test/uz/guest-gate/login?path=%2Fuz%2Fgames%2Fonline",
};

function setup(location = { pathname: "/uz/games/online/627248", search: "?m=math", hash: "" }) {
    const replaced = [];
    const history = { state: null, replaceState: (state, title, url) => replaced.push(url) };
    const storage = createStorage();
    return { replaced, storage, routing: createRouting({ config, history, location, storage }) };
}

test("which screen an address means", () => {
    assert.deepEqual(readAddress(config), { screen: "room", code: "627248", inviteToken: "", watchToken: "" });
    assert.equal(readAddress({ screen: "invite", inviteToken: "abcd1234-_" }).screen, "invite");
    assert.equal(readAddress({ screen: "create" }).screen, "create");
    assert.equal(readAddress({ screen: "room", roomCode: "12" }).screen, "entry");
    assert.equal(readAddress({ screen: "invite", inviteToken: "a b" }).screen, "entry");
    assert.equal(readAddress({}).screen, "entry");
});

test("U-50: the address for watching keeps its screen also when the token is missing or broken", () => {
    assert.deepEqual(readAddress({ screen: "watch", watchToken: "ab_cd-12" }), { screen: "watch", code: "", inviteToken: "", watchToken: "ab_cd-12" });
    assert.equal(readAddress({ screen: "watch", watchToken: "ab cd<12>" }).watchToken, "abcd12");
    assert.equal(readAddress({ screen: "watch", watchToken: "a".repeat(200) }).watchToken.length, 96);
    assert.equal(readAddress({ screen: "watch" }).screen, "watch");
});

test("N-02 and N-07: the room has its address and loses the share mark", () => {
    const view = setup();
    view.routing.goToRoom("111222");
    view.routing.goToRoom("x");
    view.routing.dropShareMark();
    assert.deepEqual(view.replaced, ["https://edugames.test/uz/games/online/111222", "/uz/games/online/627248"]);
    const clean = setup({ pathname: "/uz/games/online/627248", search: "", hash: "" });
    clean.routing.dropShareMark();
    assert.deepEqual(clean.replaced, []);
});

test("N-04: the sign-in link of an invitation leads back to the room", () => {
    const url = new URL(setup().routing.signInUrl("627248"));
    assert.equal(url.pathname, "/uz/guest-gate/login");
    assert.equal(url.searchParams.get("path"), "/uz/games/online/627248");
});

test("W-05: another language changes the address and the links", () => {
    const view = setup();
    view.routing.setLocale("ru");
    assert.equal(view.replaced[0], "/ru/games/online/627248?m=math");
    assert.equal(view.routing.roomUrl("627248"), "https://edugames.test/ru/games/online/627248");
    assert.equal(view.routing.entryUrl(), "https://edugames.test/ru/games/online");
    assert.equal(new URL(view.routing.signInUrl("627248")).searchParams.get("path"), "/ru/games/online/627248");
});

test("N-05: a message crosses a redirect once, as a code", () => {
    const view = setup();
    view.routing.stashNotice("kicked");
    assert.equal(view.routing.takeNotice(), "kicked");
    assert.equal(view.routing.takeNotice(), "");
    view.routing.stashNotice("<b>Salom</b>");
    assert.equal(view.routing.takeNotice(), "");
    const blocked = createRouting({ config, history: {}, location: {}, storage: null });
    assert.equal(blocked.stashNotice("kicked"), false);
    assert.equal(blocked.takeNotice(), "");
});

function guard(view) {
    const calls = [];
    const history = {
        pushState: (state, title, url) => calls.push(`push ${url}`),
        back: () => calls.push("back"),
    };
    const back = createBackGuard({
        history,
        view: () => view.name,
        ask: () => calls.push("ask"),
        closeDialog: () => calls.push("close"),
        toEntry: () => calls.push("entry"),
        url: () => "/room",
    });
    back.arm();
    back.arm();
    calls.length = 0;
    return { back, calls };
}

test("N-06: lobby and match ask, stay keeps the entry, the next Back asks again", () => {
    for (const name of ["lobby", "match"]) {
        const view = guard({ name });
        view.back.handlePopState();
        assert.deepEqual(view.calls, ["push /room", "ask"]);
        assert.equal(view.back.asking(), true);
        view.back.stay();
        assert.equal(view.back.asking(), false);
        view.back.handlePopState();
        assert.deepEqual(view.calls, ["push /room", "ask", "push /room", "ask"]);
    }
});

test("N-06: a dialog closes, the result goes to the entry page, elsewhere Back is Back", () => {
    const dialog = guard({ name: "dialog" });
    dialog.back.handlePopState();
    assert.deepEqual(dialog.calls, ["push /room", "close"]);
    const result = guard({ name: "result" });
    result.back.handlePopState();
    assert.deepEqual(result.calls, ["entry"]);
    const other = guard({ name: "join" });
    other.back.handlePopState();
    assert.deepEqual(other.calls, ["back"]);
});

test("CR-09: the addresses of a new game, an invitation and watching follow the chosen language", () => {
    const view = setup();
    const routing = createRouting({
        config: { ...config, createUrl: "https://edugames.test/uz/games/online/new", inviteUrlTemplate: "https://edugames.test/uz/games/online/invite/__TOKEN__" },
        history: { state: null, replaceState() {} },
        location: { pathname: "/uz/games/online/627248", search: "", hash: "" },
        storage: view.storage,
    });
    assert.equal(routing.createUrl(), "https://edugames.test/uz/games/online/new");
    routing.setLocale("ru");
    assert.equal(routing.createUrl(), "https://edugames.test/ru/games/online/new");
    assert.equal(routing.inviteUrl("abc12345"), "https://edugames.test/ru/games/online/invite/abc12345");
    assert.equal(inLocale("/uz/games/online/watch", "de"), "/de/games/online/watch");
    assert.equal(inLocale("/uz/games/online/watch", ""), "/uz/games/online/watch");
});

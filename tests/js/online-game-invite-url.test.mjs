import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { describe, it } from "node:test";

import { createLobbyView } from "../../resources/game-online/lobby/invite.js";
import { createRouting } from "../../resources/game-online/routing.js";
import { fakeNode } from "./online-game/fake-dom.mjs";

const { toCanvas } = createRequire(import.meta.url)("qrcode");

function canvas() {
    const drawn = fakeNode();
    drawn.style = {};
    drawn.getContext = () => ({
        clearRect() {},
        createImageData: (width, height) => ({ data: new Uint8ClampedArray(width * height * 4) }),
        putImageData: (image) => (drawn.pixels = Buffer.from(image.data).toString("base64")),
    });
    return drawn;
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 50));

async function lobby(mode, connection = "online", locale = "", { notice = "", side = "host" } = {}) {
    globalThis.window = { addEventListener() {}, removeEventListener() {}, matchMedia: () => ({ matches: true, addEventListener() {}, removeEventListener() {} }), location: { href: "https://edugames.uz/uz/games/online/123456" } };
    const root = fakeNode();
    const drawn = canvas();
    root.querySelector("[data-qr-inline]").querySelector = () => drawn;
    root.querySelector("[data-qr-dialog]").hidden = true;
    root.querySelector("[data-lobby-head]").style = {};
    const config = {
        roomUrlTemplate: "https://edugames.uz/uz/games/online/__CODE__",
        inviteUrlTemplate: "https://edugames.uz/uz/games/online/invite/__TOKEN__",
    };
    const routing = createRouting({ config, history: { replaceState() {} }, location: { pathname: "/uz/games/online/123456", search: "", hash: "" } });
    routing.takeNotice = () => notice;
    if (locale) {
        routing.setLocale(locale);
    }
    const view = createLobbyView({
        root,
        t: (key) => key,
        actions: { invite: async () => ({ ok: true, token: "aaaabbbbcccc", expiresAt: 900000 }) },
        clock: { now: () => 0, remaining: () => 0 },
        config,
        routing,
        openOverlay: () => () => {},
    });
    view.render(
        {
            screen: "lobby",
            code: "123456",
            mode,
            mySide: side,
            connection,
            opponentType: "human",
            players: { host: { name: "Anvar" }, guest: null },
        },
        null,
    );
    await settle();
    view.destroy();
    delete globalThis.window;
    const shared = new URL(root.querySelector("[data-share-telegram]").href).searchParams.get("url");
    return { unlisted: !root.querySelector("[data-lobby-unlisted]").hidden, shared, qr: drawn.pixels, offline: !root.querySelector("[data-lobby-offline]").hidden };
}

async function qrOf(url) {
    const drawn = canvas();
    await toCanvas(drawn, url, { width: 280, margin: 1 });
    return drawn.pixels;
}

describe("the online room invite link", () => {
    it("carries the room mode on the shared link and in the QR picture", async () => {
        for (const mode of ["math", "subject"]) {
            const { shared, qr } = await lobby(mode);
            assert.equal(shared, `https://edugames.uz/uz/games/online/123456?m=${mode}`);
            assert.equal(qr, await qrOf(`https://edugames.uz/uz/games/online/invite/aaaabbbbcccc?m=${mode}`));
        }
    });

    it("CR-09: follows the chosen language on the shared link and in the QR picture", async () => {
        const { shared, qr } = await lobby("math", "online", "ru");
        assert.equal(shared, "https://edugames.uz/ru/games/online/123456?m=math");
        assert.equal(qr, await qrOf("https://edugames.uz/ru/games/online/invite/aaaabbbbcccc?m=math"));
    });

    it("QA-06: tells the host that the full list made his game private, and only him", async () => {
        assert.equal((await lobby("math", "online", "", { notice: "listed_full" })).unlisted, true);
        assert.equal((await lobby("math")).unlisted, false);
        assert.equal((await lobby("math", "online", "", { notice: "listed_full", side: "guest" })).unlisted, false);
    });

    it("leaves the mode out rather than guessing one when the room state does not carry it", async () => {
        const { shared, qr } = await lobby("");
        assert.equal(shared, "https://edugames.uz/uz/games/online/123456");
        assert.equal(qr, await qrOf("https://edugames.uz/uz/games/online/invite/aaaabbbbcccc"));
    });

    it("tells a lost connection, not the first connect", async () => {
        assert.equal((await lobby("math", "connecting")).offline, false);
        assert.equal((await lobby("math", "reconnecting")).offline, true);
    });

    it("ships no console call", () => {
        const source = readFileSync(new URL("../../resources/game-online/lobby/invite.js", import.meta.url), "utf8");
        assert.equal(/console\s*\./.test(source), false);
    });
});

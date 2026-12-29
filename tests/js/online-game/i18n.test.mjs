import { test } from "node:test";
import assert from "node:assert/strict";
import { createI18n } from "../../../resources/game-online/i18n.js";

const uz = { screens: { lobby: { code: "Kod :code, :codeTime" } }, errors: { room_full: "To'la", server_error: "Xato", answer_too_early: "Kuting :nextAt" } };

test("W-02: named keys with the placeholders of Laravel", () => {
    const i18n = createI18n({ messages: uz, locale: "uz" });
    assert.equal(i18n.t("screens.lobby.code", { code: "$1", codeTime: "12:40" }), "Kod $1, 12:40");
    assert.equal(i18n.t("screens.lobby.missing"), "screens.lobby.missing");
    assert.equal(i18n.t("screens.lobby"), "screens.lobby");
    assert.equal(i18n.t("screens.constructor.name"), "screens.constructor.name");
});

test("E-06: the text of a refusal", () => {
    const i18n = createI18n({ messages: uz, locale: "uz" });
    assert.equal(i18n.refusalText({ error_code: "room_full", error: "server" }), "To'la");
    assert.equal(i18n.refusalText({ error_code: "answer_too_early", params: { nextAt: 5 } }), "Kuting 5");
    assert.equal(i18n.refusalText({ error_code: "new_code", error: "Server matni" }), "Server matni");
    assert.equal(i18n.refusalText({ error: "Server matni" }), "Server matni");
    assert.equal(i18n.refusalText({}), "Xato");
});

test("W-05: another language is loaded and its listeners are told", async () => {
    const urls = [];
    let release;
    const i18n = createI18n({
        messages: uz,
        locale: "uz",
        loadUrlTemplate: "/__LOCALE__/translations",
        fetch: async (url) => {
            urls.push(url);
            if (url.startsWith("/de")) {
                await new Promise((resolve) => (release = resolve));
            }
            if (url.startsWith("/es")) {
                return { json: async () => ({ ok: false }) };
            }
            return { json: async () => ({ ok: true, messages: { errors: { room_full: url } } }) };
        },
    });
    const heard = [];
    i18n.onChange((locale) => heard.push(locale));
    const slow = i18n.use("de");
    assert.equal(await i18n.use("ru"), true);
    release();
    assert.equal(await slow, false);
    assert.equal(await i18n.use("es"), false);
    assert.equal(await i18n.use("ru"), true);
    assert.deepEqual(heard, ["ru"]);
    assert.equal(i18n.locale(), "ru");
    assert.equal(i18n.t("errors.room_full"), "/ru/translations");
    assert.equal(urls.length, 3);
});

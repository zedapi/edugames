import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";

const source = await readFile(
  new URL("../../resources/game-online/script.js", import.meta.url),
  "utf8",
);

function slice(from, to) {
  const start = source.indexOf(from);
  const end = source.indexOf(to, start);
  assert.ok(start >= 0 && end > start, from);
  return source.slice(start, end);
}

const REASON = "Bu room sizning hisobingizda ochilgan. Raqib boshqa hisobdan kirsin.";
const translations = {
  [REASON]: "<b>Another account</b>",
  "Roomga kirib bo'lmadi.": "Could not join",
  "Taklif havolasi yaroqsiz yoki band.": "Invite unavailable",
};

async function refusedJoin(invite, reply) {
  const box = { hidden: true, className: "", textContent: "" };
  const state = {
    socket: { connected: true, emit: (_event, _payload, ack) => ack(reply) },
    pendingInviteMeta: invite ? { token: "t", code: "123456" } : null,
  };
  const els = { joinAlertBox: box, joinCodeInput: { value: "123456" }, guestTeamInput: { value: "Team" } };
  const run = new Function(
    "state",
    "els",
    "translations",
    "markAudioUserActivated",
    "sanitizeName",
    "validatePlayerName",
    "setJoinCodeLock",
    slice("function interpolateText(", "function iconNode(") +
      slice("function showAlert(type, message, target)", "if (!target) {") +
      "}" +
      slice("async function joinRoom()", "function startGame()") +
      "return joinRoom();",
  );
  await run(state, els, translations, () => {}, (value) => value, async () => true, () => {});
  return box.textContent;
}

for (const invite of [false, true]) {
  const route = invite ? "by invite" : "by code";

  test("a refused join " + route + " shows the translated reason as text", async () => {
    assert.equal(await refusedJoin(invite, { ok: false, error: REASON }), "<b>Another account</b>");
  });

  test("a refused join " + route + " without a reason shows the general text", async () => {
    assert.equal(
      await refusedJoin(invite, { ok: false }),
      invite ? "Invite unavailable" : "Could not join",
    );
  });
}

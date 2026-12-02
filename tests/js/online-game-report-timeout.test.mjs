import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";

test("room reports fail closed through a bounded Socket.IO acknowledgement", async () => {
  const source = await readFile(
    new URL("../../resources/game-online/script.js", import.meta.url),
    "utf8",
  );
  const start = source.indexOf("function submitRoomReport()");
  const end = source.indexOf("function announceVisibilityDowngrade", start);
  const submit = source.slice(start, end);

  assert.match(submit, /state\.socket\.connected/);
  assert.match(submit, /\.timeout\(LOBBY_ACK_TIMEOUT_MS\)/);
  assert.match(submit, /function \(err, res\)/);
  assert.match(submit, /confirmReportBtn\.disabled = false/);
  assert.match(submit, /if \(!err && res && res\.ok\)/);
});

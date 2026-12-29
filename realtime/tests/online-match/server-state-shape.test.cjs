"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const path = require("node:path");
const { pathToFileURL } = require("node:url");
const { started, withServer } = require("./room.cjs");

const FIXTURE = pathToFileURL(path.join(__dirname, "../../../tests/browser/support/online-tug-match.mjs")).href;
const keys = (value) => Object.keys(value).sort();

test("QA-14: the scripted room of the browser cases has the keys of a real one", withServer(async (harness) => {
  const { scriptedPlayer, scriptedRoom } = await import(FIXTURE);
  const real = (await started(harness)).state();
  const scripted = scriptedRoom({
    status: "active",
    phase: "play",
    players: { host: scriptedPlayer("Aziza", 0), guest: scriptedPlayer("Bekzod", 0) },
  });

  assert.deepEqual(keys(scripted), keys(real));
  assert.deepEqual(keys(scripted.subject), keys(real.subject));
  for (const side of ["host", "guest"]) {
    assert.deepEqual(keys(scripted.players[side]), keys(real.players[side]), side);
  }
}));

"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, playableRows } = require("./support/quiz-server-harness.cjs");

const COVER_UUID = "11111111-2222-3333-4444-555555555555";

function blockedCover() {
  return {
    uuid: COVER_UUID,
    disk: "cdn",
    metadata: {
      refused: true,
      cdn: { uuid: COVER_UUID, status: "failed", scan_status: "clean", unavailable_reason: "blocked" },
    },
  };
}

function readyCover() {
  return {
    uuid: COVER_UUID,
    disk: "cdn",
    metadata: { cdn: { uuid: COVER_UUID, status: "ready", scan_status: "clean", unavailable_reason: null } },
  };
}

async function hostedRoom(t, cover, visibility = "private") {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  harness.addSubject(107, 7, playableRows(5), visibility, cover);
  const host = harness.connect({ uid: 7 });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  assert.equal(created.ok, true, "create refused: " + created.error);
  return host;
}

async function roomTheme(t, cover, visibility = "private") {
  return (await hostedRoom(t, cover, visibility)).lastState().roomTheme;
}

test("a cover the CDN will never serve never reaches the room", async (t) => {
  const theme = await roomTheme(t, blockedCover());

  assert.equal(theme.useCoverImage, false, "a blocked cover was handed to the room");
  assert.equal(theme.coverImageUrl, "", "a blocked cover still produced an image url");
});

test("a ready cover still reaches the room", async (t) => {
  const theme = await roomTheme(t, readyCover());

  assert.equal(theme.useCoverImage, true, "a ready cover was withheld from the room");
  assert.ok(theme.coverImageUrl.startsWith("/uz/images/" + COVER_UUID + "?g="), "unexpected cover url " + theme.coverImageUrl);
  assert.match(theme.coverImageUrl, /\?g=[A-Za-z0-9_-]+\.[0-9a-f]{64}$/, "the cover url carries no room-media grant");
});

test("a public subject's cover carries no grant, so it keeps its shared cache entry", async (t) => {
  const theme = await roomTheme(t, readyCover(), "public");

  assert.equal(theme.useCoverImage, true, "a public cover was withheld from the room");
  assert.equal(theme.coverImageUrl, "/uz/images/" + COVER_UUID, "a public cover url is not plain: " + theme.coverImageUrl);
});

test("the host switching themes in the room cannot bring a refused cover back", async (t) => {
  const host = await hostedRoom(t, blockedCover());

  const changed = await host.call("quiz:host:settings", { theme: { preset: "ocean", use_cover_image: true } });

  assert.equal(changed.ok, true, "settings refused: " + changed.error);
  assert.equal(changed.roomTheme.useCoverImage, false, "the refused cover came back on a theme change");
  assert.equal(changed.roomTheme.coverImageUrl, "", "the refused cover produced a url on a theme change");
});

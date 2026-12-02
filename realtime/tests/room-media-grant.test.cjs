"use strict";

const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const test = require("node:test");
const { buildRoomMediaGrant } = require("../lib/socket-token.cjs");
const { loadQuizServer, playableRows } = require("./support/quiz-server-harness.cjs");

const SECRET = "room-media-grant-secret";
const IMAGE_UUID = "99999999-8888-7777-6666-555555555555";

function mint(subjectId, overrides) {
  return buildRoomMediaGrant(subjectId, Object.assign({ secret: SECRET, audience: "online-quiz", ttlSeconds: 14400 }, overrides || {}));
}

function payloadOf(grant) {
  const part = grant.split(".")[0];
  return JSON.parse(Buffer.from(part.replace(/-/g, "+").replace(/_/g, "/"), "base64").toString("utf8"));
}

// MediaImageController reads exactly these fields, so a change here is a change to the wire format
// the PHP side verifies in tests/Feature/RoomMediaGrantTest.php.
test("the grant carries the subject, the audience and the room-media purpose", () => {
  const now = 1_800_000_000;
  const payload = payloadOf(mint(42, { nowSec: now }));

  assert.equal(payload.subject, 42);
  assert.equal(payload.aud, "online-quiz");
  assert.equal(payload.purpose, "room-media");
  assert.equal(payload.iat, now);
  assert.equal(payload.exp, now + 14400);
  assert.match(String(payload.nonce), /^[0-9a-f]{16}$/);
});

test("the signature is the hmac of the payload part under the realtime secret", () => {
  const grant = mint(7);
  const [part, signature] = grant.split(".");

  assert.equal(signature, crypto.createHmac("sha256", SECRET).update(part).digest("hex"));
  assert.notEqual(signature, crypto.createHmac("sha256", "other-secret").update(part).digest("hex"));
});

test("no grant is minted without a subject, a secret, an audience or a lifetime", () => {
  assert.equal(mint(0), "");
  assert.equal(mint(-1), "");
  assert.equal(mint("abc"), "");
  assert.equal(mint(5, { secret: "" }), "");
  assert.equal(mint(5, { audience: "" }), "");
  assert.equal(mint(5, { ttlSeconds: 0 }), "");
});

test("two grants for one subject differ, so a grant is not a stable identifier", () => {
  assert.notEqual(mint(9), mint(9));
});

// `online-quiz-server.cjs` exports nothing, so the snapshot builder is taken from the shipped
// source the way the browser specs slice theirs.
function shippedSnapshotBuilder() {
  const source = require("node:fs").readFileSync(
    require("node:path").join(__dirname, "..", "online-quiz-server.cjs"),
    "utf8",
  );
  const start = source.indexOf("function buildRoomSettingsSnapshot(room) {");
  const end = source.indexOf("\nfunction buildRoomQuestionAnalytics(");
  assert.ok(start >= 0 && end > start, "buildRoomSettingsSnapshot was not found in the server source");

  return new Function(source.slice(start, end) + "\nreturn buildRoomSettingsSnapshot;")();
}

test("the row stored for a finished room keeps the cover path and drops the grant", () => {
  const buildRoomSettingsSnapshot = shippedSnapshotBuilder();
  const grant = mint(31);

  const snapshot = buildRoomSettingsSnapshot({
    showQuestionsOnDevices: true,
    subjectTheme: { preset: "ocean", useCoverImage: true, coverImageUrl: "/uz/images/abc?g=" + grant },
  });

  assert.equal(snapshot.theme.coverImageUrl, "/uz/images/abc");
  assert.ok(!JSON.stringify(snapshot).includes(grant), "the stored snapshot still carries the grant");
  assert.equal(snapshot.theme.preset, "ocean");
  assert.equal(snapshot.theme.useCoverImage, true);
});

test("a room with no theme still stores a snapshot", () => {
  assert.equal(shippedSnapshotBuilder()({ showQuestionsOnDevices: false }).theme, null);
});

function rowsWithImage() {
  return playableRows(5).map((row) =>
    Object.assign(row, { image_uuid: IMAGE_UUID, image_disk: "local", image_path: "questions/room.webp" }),
  );
}

async function firstQuestion(t, visibility) {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  harness.addMediaFile("questions/room.webp");
  harness.addSubject(107, 7, rowsWithImage(), visibility);

  const host = harness.connect({ uid: 7 });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  assert.equal(created.ok, true, "create refused: " + created.error);

  const player = harness.connect({});
  const joined = await player.call("quiz:player:join", { pin: created.pin, nickname: "Pupil" });
  assert.equal(joined.ok, true, "join refused: " + joined.error);

  assert.equal((await host.call("quiz:host:start")).ok, true, "start refused");

  return player.lastState().question;
}

test("a private subject's question image reaches the player with the grant on it", async (t) => {
  const question = await firstQuestion(t, "private");

  assert.ok(question.imageUrl.startsWith("/uz/images/" + IMAGE_UUID + "?g="), "unexpected url " + question.imageUrl);
  assert.match(question.imageUrl, /\?g=[A-Za-z0-9_-]+\.[0-9a-f]{64}$/, "the question url carries no room-media grant");
});

test("a public subject's question image carries no grant", async (t) => {
  const question = await firstQuestion(t, "public");

  assert.equal(question.imageUrl, "/uz/images/" + IMAGE_UUID, "a public question url is not plain: " + question.imageUrl);
});

function cdnRows() {
  return playableRows(5).map((row) =>
    Object.assign(row, { image_uuid: IMAGE_UUID, image_disk: "cdn", image_path: "cdn/" + IMAGE_UUID }),
  );
}

async function firstQuestionWith(t, visibility, rows) {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  harness.addSubject(107, 7, rows, visibility);

  const host = harness.connect({ uid: 7 });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  assert.equal(created.ok, true, "create refused: " + created.error);

  const player = harness.connect({});
  assert.equal((await player.call("quiz:player:join", { pin: created.pin, nickname: "Pupil" })).ok, true);
  assert.equal((await host.call("quiz:host:start")).ok, true, "start refused");

  return player.lastState().question;
}

test("a cdn-stored question image reaches the room, which no file check on this host can confirm", async (t) => {
  const question = await firstQuestionWith(t, "private", cdnRows());

  assert.ok(question.imageUrl.startsWith("/uz/images/" + IMAGE_UUID + "?g="), "unexpected url " + question.imageUrl);
  assert.equal(question.mediaVisible, true, "a cdn question image left the room with no media to reveal");
});

test("a cdn-stored question image of a public subject carries no grant", async (t) => {
  const question = await firstQuestionWith(t, "public", cdnRows());

  assert.equal(question.imageUrl, "/uz/images/" + IMAGE_UUID);
});

test("a local question image whose file is gone still reaches the room with no url", async (t) => {
  const question = await firstQuestionWith(t, "private", rowsWithImage());

  assert.equal(question.imageUrl, "", "a missing local file produced an image url");
  assert.equal(question.mediaVisible, false);
});

test("a blocked cdn question image is flagged and never linked, as the cover is", async (t) => {
  const blocked = cdnRows().map((row) =>
    Object.assign(row, {
      image_metadata: JSON.stringify({ cdn: { status: "failed", scan_status: "clean", unavailable_reason: "blocked" } }),
    }),
  );

  const question = await firstQuestionWith(t, "private", blocked);

  assert.equal(question.imageUrl, "", "a blocked cdn image was linked into the room");
  assert.equal(question.imageUnavailable, true, "a blocked cdn image lost its unavailable flag");
  assert.equal(question.mediaVisible, false, "a blocked cdn image left the room with media to reveal");
});

test("an unexpected disk spelling falls back to the file check, which refuses it", async (t) => {
  const odd = cdnRows().map((row) => Object.assign(row, { image_disk: "CDN " }));

  const question = await firstQuestionWith(t, "private", odd);

  assert.equal(question.imageUrl, "", "an unrecognised disk name was read as cdn");
  assert.equal(question.imageUnavailable, false);
});

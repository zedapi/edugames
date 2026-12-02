"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  createDirectory,
  directorySize,
  buildEntry,
  upsert,
  remove,
  list,
  lobbyAccessRefusal,
  ACCESS_DISABLED,
  ACCESS_UNAUTHENTICATED,
  ACCESS_IN_ROOM,
} = require("../lib/lobby-directory.cjs");

// Fixtures carry DISTINCT createdAt seconds. A fixture where every room shares a
// timestamp hides the sort seam, and the cursor case needs a pair that shares
// one to show the (createdAt, code) seam.
const BASE_MS = 1789000000000;
const NOW_MS = BASE_MS + 60000;

function makeRoom(overrides) {
  var o = overrides && typeof overrides === "object" ? overrides : {};
  var createdAt = Number.isFinite(o.createdAt) ? o.createdAt : BASE_MS;

  return {
    code: String(o.code == null ? "100100" : o.code),
    visibility: Object.prototype.hasOwnProperty.call(o, "visibility")
      ? o.visibility
      : "public",
    status: o.status || "waiting",
    mode: o.mode || "subject",
    language: Object.prototype.hasOwnProperty.call(o, "language")
      ? o.language
      : "uz",
    timeLimitSec: o.timeLimitSec == null ? 60 : o.timeLimitSec,
    createdAt: createdAt,
    waitDeadlineAt:
      o.waitDeadlineAt == null ? NOW_MS + 600000 : o.waitDeadlineAt,
    subject: { id: 7, name: o.subjectName || "Kasrlar" },
    players: {
      host: {
        name: o.hostName || "oqituvchi",
        connected: o.hostConnected !== false,
        questionQueue: new Array(o.questionCount == null ? 10 : o.questionCount),
      },
      guest: {
        name: "Foydalanuvchi",
        connected: !!o.guestConnected,
        identityId: o.guestIdentityId || "",
        isBot: !!o.isBot,
      },
    },
  };
}

// A directory plus the `rooms` map it is a cache over, wired the way the server
// wires them.
function makeWorld(roomSpecs, maxEntries) {
  var directory = createDirectory({ maxEntries: maxEntries || 200 });
  var rooms = new Map();

  (roomSpecs || []).forEach(function (spec) {
    var room = makeRoom(spec);
    rooms.set(room.code, room);
    var entry = buildEntry(room);
    if (entry) upsert(directory, entry);
  });

  return {
    directory: directory,
    rooms: rooms,
    resolveRoom: function (code) {
      return rooms.get(code) || null;
    },
  };
}

function codesOf(page) {
  return page.rooms.map(function (entry) {
    return entry.code;
  });
}

test("upsert replaces by code and never duplicates a room", () => {
  const world = makeWorld([{ code: "100100", createdAt: BASE_MS, hostName: "alisher" }]);

  const again = upsert(
    world.directory,
    buildEntry(makeRoom({ code: "100100", createdAt: BASE_MS, hostName: "dilnoza" })),
  );

  assert.equal(again.ok, true);
  assert.equal(again.replaced, true);
  assert.equal(directorySize(world.directory), 1);

  const page = list(world.directory, { resolveRoom: world.resolveRoom, now: NOW_MS });
  assert.equal(page.total, 1);
  assert.equal(page.rooms.length, 1);
  assert.equal(page.rooms[0].hostName, "dilnoza");

  assert.equal(remove(world.directory, "100100"), true);
  assert.equal(directorySize(world.directory), 0);
});

test("list sorts by createdAt ascending with the code as tiebreak", () => {
  const world = makeWorld([
    { code: "100400", createdAt: BASE_MS + 3000 },
    { code: "100100", createdAt: BASE_MS + 1000 },
    { code: "100300", createdAt: BASE_MS + 2000 },
    { code: "100200", createdAt: BASE_MS + 2000 },
  ]);

  const page = list(world.directory, {
    resolveRoom: world.resolveRoom,
    now: NOW_MS,
    limit: 10,
  });

  assert.deepEqual(codesOf(page), ["100100", "100200", "100300", "100400"]);
  assert.equal(page.total, 4);
  assert.equal(page.cursor, null);
});

test("the cursor pages without a gap or a repeat across a shared-timestamp boundary", () => {
  // 100200 and 100300 share a createdAt and straddle the page boundary: a
  // cursor built on createdAt alone skips 100300, one built on an index repeats
  // or skips as soon as an entry is delisted between the two reads.
  const world = makeWorld([
    { code: "100100", createdAt: BASE_MS + 1000 },
    { code: "100200", createdAt: BASE_MS + 2000 },
    { code: "100300", createdAt: BASE_MS + 2000 },
    { code: "100400", createdAt: BASE_MS + 3000 },
    { code: "100500", createdAt: BASE_MS + 4000 },
  ]);

  const seen = [];
  let cursor = null;
  let guard = 0;

  do {
    const page = list(world.directory, {
      resolveRoom: world.resolveRoom,
      now: NOW_MS,
      limit: 2,
      cursor: cursor,
    });
    assert.equal(page.total, 5);
    seen.push.apply(seen, codesOf(page));
    cursor = page.cursor;
    guard += 1;
  } while (cursor && guard < 10);

  assert.deepEqual(seen, ["100100", "100200", "100300", "100400", "100500"]);
  assert.equal(new Set(seen).size, seen.length);

  const boundary = list(world.directory, {
    resolveRoom: world.resolveRoom,
    now: NOW_MS,
    limit: 1,
    cursor: String(BASE_MS + 2000) + ":100200",
  });
  assert.deepEqual(codesOf(boundary), ["100300"]);
});

test("maxEntries refuses the new entry and evicts nothing", () => {
  const world = makeWorld(
    [
      { code: "100100", createdAt: BASE_MS + 1000 },
      { code: "100200", createdAt: BASE_MS + 2000 },
    ],
    2,
  );

  const overflow = makeRoom({ code: "100300", createdAt: BASE_MS + 3000 });
  world.rooms.set(overflow.code, overflow);
  const refused = upsert(world.directory, buildEntry(overflow));

  assert.equal(refused.ok, false);
  assert.equal(refused.reason, "full");
  assert.equal(directorySize(world.directory), 2);

  const page = list(world.directory, {
    resolveRoom: world.resolveRoom,
    now: NOW_MS,
    limit: 10,
  });
  assert.deepEqual(codesOf(page), ["100100", "100200"]);

  // A room already in the directory may still refresh its entry at the cap.
  const refresh = upsert(
    world.directory,
    buildEntry(makeRoom({ code: "100100", createdAt: BASE_MS + 1000, hostName: "yangi" })),
  );
  assert.equal(refresh.ok, true);
  assert.equal(directorySize(world.directory), 2);
});

test("list drops an entry whose room is gone or no longer joinable", () => {
  const world = makeWorld([
    { code: "100100", createdAt: BASE_MS + 1000 },
    { code: "100200", createdAt: BASE_MS + 2000 },
    { code: "100300", createdAt: BASE_MS + 3000 },
    { code: "100400", createdAt: BASE_MS + 4000 },
    { code: "100500", createdAt: BASE_MS + 5000 },
  ]);

  // Every way a listed room stops being joinable, walked in one pass.
  world.rooms.delete("100100");
  world.rooms.get("100200").players.guest.connected = true;
  world.rooms.get("100300").status = "active";
  world.rooms.get("100400").players.host.connected = false;
  world.rooms.get("100500").waitDeadlineAt = NOW_MS - 1000;

  const page = list(world.directory, {
    resolveRoom: world.resolveRoom,
    now: NOW_MS,
    limit: 10,
  });

  assert.deepEqual(codesOf(page), []);
  assert.equal(page.total, 0);
  assert.deepEqual(page.dropped.sort(), [
    "100100",
    "100200",
    "100300",
    "100400",
    "100500",
  ]);
  assert.equal(directorySize(world.directory), 0);

  // Without a resolver the directory cannot be reconciled, so it lists nothing
  // rather than rooms nobody can join.
  const unreconciled = makeWorld([{ code: "100600", createdAt: BASE_MS + 6000 }]);
  const blind = list(unreconciled.directory, { now: NOW_MS, limit: 10 });
  assert.deepEqual(codesOf(blind), []);
});

// The delist table in 04-architecture-and-realtime-contract.md, iterated rather
// than sampled. This asserts the reconciliation read that makes a missed
// remove() cost one stale row; it does not prove the handlers call remove().
test("every transition in the delist table leaves the room unlistable", () => {
  const transitions = [
    ["room:join — guest seated", (room) => {
      room.players.guest.connected = true;
      room.players.guest.identityId = "u:2";
    }],
    ["room:joinByInvite — invited guest seated", (room) => {
      room.players.guest.connected = true;
    }],
    ["room:ready — guest ready", (room) => {
      room.players.guest.connected = true;
      room.status = "ready";
    }],
    ["room:start — match running", (room) => {
      room.status = "active";
    }],
    ["room:leave / disconnect — host gone", (room) => {
      room.players.host.connected = false;
    }],
    ["room:close / finalize — match finished", (room) => {
      room.status = "finished";
    }],
    ["room:rematch — private continuation", (room) => {
      room.status = "active";
      room.players.guest.connected = true;
    }],
    ["wait deadline passed", (room) => {
      room.waitDeadlineAt = NOW_MS - 1;
    }],
    ["bot fills the guest seat at creation", (room) => {
      room.players.guest.isBot = true;
    }],
    ["destroyRoom — the room is gone", null],
  ];

  transitions.forEach(function (row) {
    const label = row[0];
    const mutate = row[1];
    const world = makeWorld([{ code: "100100", createdAt: BASE_MS + 1000 }]);

    const before = list(world.directory, {
      resolveRoom: world.resolveRoom,
      now: NOW_MS,
    });
    assert.deepEqual(codesOf(before), ["100100"], label + " (baseline)");

    if (mutate) {
      mutate(world.rooms.get("100100"));
    } else {
      world.rooms.delete("100100");
    }

    const after = list(world.directory, {
      resolveRoom: world.resolveRoom,
      now: NOW_MS,
    });
    assert.deepEqual(codesOf(after), [], label);
    assert.deepEqual(after.dropped, ["100100"], label + " (dropped)");
  });
});

test("a private room never enters the directory", () => {
  const visibilities = [undefined, null, "", "private", "Public", "PUBLIC", "public"];
  const built = [];

  visibilities.forEach(function (visibility, index) {
    const room = makeRoom({
      code: "10010" + index,
      createdAt: BASE_MS + (index + 1) * 1000,
      visibility: visibility,
    });
    const entry = buildEntry(room);
    if (entry) built.push(entry.code);
  });

  assert.deepEqual(built, ["100106"]);

  const directory = createDirectory({ maxEntries: 10 });
  const privateRoom = makeRoom({ code: "100700", createdAt: BASE_MS + 7000, visibility: "private" });
  assert.equal(buildEntry(privateRoom), null);
  assert.equal(directorySize(directory), 0);
});

test("an entry carries the nine public fields and nothing identifying", () => {
  const room = makeRoom({ code: "100100", createdAt: BASE_MS + 1000, questionCount: 12 });
  room.players.host.userId = 36655;
  room.players.host.identityId = "u:36655";
  room.players.host.socketId = "AbCdEf";
  room.inviteToken = "i:secret";
  room.watchToken = "w:secret";
  room.players.host.questionQueue = new Array(12).fill({ question: "2+2", options: ["4"] });

  const entry = buildEntry(room);

  assert.deepEqual(Object.keys(entry).sort(), [
    "code",
    "createdAt",
    "hostName",
    "language",
    "mode",
    "questionCount",
    "subjectName",
    "timeLimitSec",
    "waitDeadlineAt",
  ]);
  assert.equal(entry.questionCount, 12);
  assert.equal(entry.createdAt, BASE_MS + 1000);
  assert.equal(JSON.stringify(entry).indexOf("36655"), -1);
  assert.equal(JSON.stringify(entry).indexOf("secret"), -1);
});

// O-91: the directory is sign-in only. The three refusals are one enumeration and
// are asserted together, so closing one branch cannot leave a sibling open.
test("a socket with no account is refused the directory, a signed-in one is served", () => {
  const guest = { enabled: true, authenticated: false, inRoom: false };
  const member = { enabled: true, authenticated: true, inRoom: false };

  assert.equal(lobbyAccessRefusal(guest), ACCESS_UNAUTHENTICATED);
  assert.equal(lobbyAccessRefusal(member), "");
});

test("the flag answers before identity, and a seated socket holds no feed", () => {
  assert.equal(
    lobbyAccessRefusal({ enabled: false, authenticated: true, inRoom: false }),
    ACCESS_DISABLED,
  );
  assert.equal(
    lobbyAccessRefusal({ enabled: false, authenticated: false, inRoom: false }),
    ACCESS_DISABLED,
  );
  assert.equal(
    lobbyAccessRefusal({ enabled: true, authenticated: true, inRoom: true }),
    ACCESS_IN_ROOM,
  );
});

test("an absent or non-boolean identity claim is a guest, never a member", () => {
  // The claim reaches the rule from socket.data.session, which a handshake may
  // never have written. Anything short of `true` has to fail closed, or a
  // truthy-looking value would open the listing the sign-in gate exists to close.
  [undefined, null, {}, { enabled: true }].forEach(function (context) {
    const refusal = lobbyAccessRefusal(context);
    assert.notEqual(refusal, "");
  });

  assert.equal(
    lobbyAccessRefusal({ enabled: true, authenticated: "yes", inRoom: false }),
    ACCESS_UNAUTHENTICATED,
  );
  assert.equal(
    lobbyAccessRefusal({ enabled: true, authenticated: 1, inRoom: false }),
    ACCESS_UNAUTHENTICATED,
  );
});

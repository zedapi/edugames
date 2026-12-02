"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer } = require("./support/quiz-server-harness.cjs");

function load(t) {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  return harness;
}

const LIMITED = { ok: false, error: "Juda ko'p so'rov." };

test("one account opens at most six rooms a minute however many sockets it uses", async (t) => {
  const harness = load(t);
  harness.addSubject(70, 7);
  const create = (index) =>
    harness.connect({ uid: 7, ip: "198.51.100." + index }).call("quiz:host:create", { subjectId: 70, hostName: "Teacher" });

  for (let index = 1; index <= 6; index += 1) {
    assert.equal((await create(index)).ok, true, "create " + index);
  }
  assert.deepEqual(await create(7), LIMITED);

  harness.addSubject(80, 8);
  const other = await harness.connect({ uid: 8, ip: "198.51.100.8" }).call("quiz:host:create", { subjectId: 80 });
  assert.equal(other.ok, true);

  harness.advance(60 * 1000);
  assert.equal((await create(9)).ok, true);
});

test("one address opens at most thirty rooms a minute across accounts and sockets", async (t) => {
  const harness = load(t);
  const create = (uid, ip = "192.0.2.44") => {
    harness.addSubject(1000 + uid, uid);
    return harness.connect({ uid, ip }).call("quiz:host:create", { subjectId: 1000 + uid });
  };

  for (let uid = 1; uid <= 30; uid += 1) {
    assert.equal((await create(uid)).ok, true, "create " + uid);
  }
  assert.deepEqual(await create(31), LIMITED);
  assert.equal((await create(32, "192.0.2.45")).ok, true);
});

test("a signed-out socket's refused creates leave its address free for a signed-in host", async (t) => {
  const harness = load(t);
  const guest = () => harness.connect({ ip: "192.0.2.77" });

  for (let index = 1; index <= 40; index += 1) {
    assert.equal((await guest().call("quiz:host:create", { subjectId: 1 })).error, "Boshlovchi bo'lish uchun tizimga kiring.");
  }
  harness.addSubject(90, 9);
  const host = await harness.connect({ uid: 9, ip: "192.0.2.77" }).call("quiz:host:create", { subjectId: 90 });
  assert.equal(host.ok, true);
});

test("an account's creates refused by its own limit leave its address free for another host", async (t) => {
  const harness = load(t);
  harness.addSubject(91, 11);
  const create = () => harness.connect({ uid: 11, ip: "192.0.2.78" }).call("quiz:host:create", { subjectId: 91 });

  for (let index = 1; index <= 6; index += 1) {
    assert.equal((await create()).ok, true, "create " + index);
  }
  for (let index = 7; index <= 40; index += 1) {
    assert.deepEqual(await create(), LIMITED);
  }
  harness.addSubject(92, 12);
  const other = await harness.connect({ uid: 12, ip: "192.0.2.78" }).call("quiz:host:create", { subjectId: 92 });
  assert.equal(other.ok, true);
});

test("one socket asks to create at most eight times in fifteen seconds", async (t) => {
  const harness = load(t);
  const guest = harness.connect({ ip: "192.0.2.79" });

  for (let index = 1; index <= 8; index += 1) {
    assert.equal((await guest.call("quiz:host:create", { subjectId: 1 })).error, "Boshlovchi bo'lish uchun tizimga kiring.", "call " + index);
  }
  assert.deepEqual(await guest.call("quiz:host:create", { subjectId: 1 }), LIMITED);
  harness.advance(15 * 1000);
  assert.equal((await guest.call("quiz:host:create", { subjectId: 1 })).error, "Boshlovchi bo'lish uchun tizimga kiring.");
});

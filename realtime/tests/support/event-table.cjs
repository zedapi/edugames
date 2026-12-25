"use strict";

const assert = require("node:assert/strict");

const FAILURE_LINE = /handler\]|online-ws:|uncaughtException|unhandledRejection/;

function plain(entries = {}) {
  return Object.assign(Object.create(null), entries);
}

function anyField() {
  return new Proxy(plain(), {
    get: (target, key) => (key === "then" ? undefined : anyField()),
    getOwnPropertyDescriptor: () => ({ configurable: true, enumerable: true, value: anyField() }),
  });
}

const WHOLE_PAYLOADS = 9;

const FIELD_VALUES = [
  ["an object", () => ({})],
  ["an array", () => [1, [2]]],
  ["null", () => null],
  ["a nested object", () => plain({ inner: plain() })],
  ["a list of objects", () => [plain(), null]],
  ["a boolean", () => true],
];

function fieldPaths(sample, prefix = []) {
  return Object.keys(sample).flatMap((key) => {
    const value = sample[key];
    const path = [...prefix, key];
    const nested = value && typeof value === "object" && !Array.isArray(value) ? fieldPaths(value, path) : [];
    return [path, ...nested];
  });
}

function withField(sample, path, value) {
  const copy = structuredClone(sample);
  let holder = copy;
  for (const key of path.slice(0, -1)) holder = holder[key];
  holder[path[path.length - 1]] = value;
  return copy;
}

function argumentLists(sample) {
  const lists = [
    ["no payload", []],
    ["an undefined payload", [undefined]],
    ["a null payload", [null]],
    ["an empty object", [{}]],
    ["an array payload", [[1, [2], null]]],
    ["a text payload", ["text"]],
    ["a number payload", [5]],
    ["a bare object", [plain()]],
    ["objects in every field", [anyField()]],
  ];
  for (const path of fieldPaths(sample || {})) {
    for (const [label, make] of FIELD_VALUES) {
      lists.push([path.join(".") + " as " + label, [withField(sample, path, make())]]);
    }
  }
  return lists;
}

async function eventsAndSamples(load, scene) {
  const harness = load();
  try {
    const { client, samples } = await scene.build(harness);
    return { events: client.events(), samples };
  } finally {
    harness.dispose();
  }
}

async function settled(harness, done) {
  const deadline = Date.now() + 2000;
  while (!done() && Date.now() < deadline) await new Promise((resolve) => setImmediate(resolve));
  await harness.settle();
}

async function answerProblems(load, scene, event, index, withAck) {
  const harness = load();
  try {
    const { client, samples } = await scene.build(harness);
    const [label, args] = argumentLists(samples[event])[index];
    const name = [event, label, withAck ? "with an acknowledgement" : "without one"].join(", ");
    harness.logs.length = 0;
    let answers = 0;
    const ack = () => { answers += 1; };
    const sent = client.send(event, withAck ? [...args, ack] : args);
    const expected = withAck && event !== "disconnect" ? 1 : 0;
    await settled(harness, () => answers >= expected || sent.failure);
    const problems = [];
    if (sent.failure) problems.push(name + ": left the handler: " + sent.failure.message);
    if (harness.exits.length > 0) problems.push(name + ": the process ended");
    if (harness.logs.some((line) => FAILURE_LINE.test(line))) problems.push(name + ": the payload was not read cleanly");
    if (answers !== expected) problems.push(name + ": " + answers + " acknowledgements instead of " + expected);
    return problems;
  } finally {
    harness.dispose();
  }
}

async function assertEveryEventAnswers(load, scene) {
  const { events, samples } = await eventsAndSamples(load, scene);
  assert.ok(events.length > 0);
  assert.deepEqual(Object.keys(samples).filter((event) => !events.includes(event)), []);
  const problems = [];
  for (const event of events) {
    const count = argumentLists(samples[event]).length;
    for (let index = 0; index < count; index += 1) {
      problems.push(...await answerProblems(load, scene, event, index, true));
      if (index < WHOLE_PAYLOADS) problems.push(...await answerProblems(load, scene, event, index, false));
    }
  }
  assert.equal(problems.length, 0, problems.length + " problems, first ones:\n" + problems.slice(0, 12).join("\n"));
}

async function assertEveryFailureStaysInside(load, scene) {
  const { events } = await eventsAndSamples(load, scene);
  for (const event of events) {
    const harness = load();
    try {
      const { client } = await scene.build(harness);
      harness.logs.length = 0;
      let answers = 0;
      if (event === "disconnect") harness.broken.emit = true;
      const sent = client.send(event, event === "disconnect" ? ["transport close"] : [{ note: "private text" }, () => {
        answers += 1;
        throw new Error("acknowledgement failed");
      }]);
      await settled(harness, () => event === "disconnect" || answers > 0 || sent.failure);
      assert.equal(sent.failure, null, event + ": the handler let a failure out");
      assert.deepEqual(harness.exits, [], event + ": the process ended");
      assert.equal(answers, event === "disconnect" ? 0 : 1, event + ": acknowledgements");
      const lines = harness.logs.filter((line) => FAILURE_LINE.test(line));
      assert.ok(lines.length <= 1, event + ": at most one log line");
      assert.ok(lines.every((line) => line.includes(event) && !line.includes("private text")), event + ": the log names the event only");
    } finally {
      harness.dispose();
    }
  }
}

module.exports = { assertEveryEventAnswers, assertEveryFailureStaysInside };

"use strict";

const { KEYS, LEVELS } = require("./show/library.cjs");

const LOCALES = ["en", "uz", "ru", "de", "es"];
const TIMEOUT_MS = 2000;
const MAX_ANSWER_BYTES = 16384;

function isWholeNumber(value) {
  return Number.isSafeInteger(value) && value >= 0;
}

const CODE = /^[0-9a-f]{32}$/;
const MAX_CAPTION = 60;
const MAX_VERSION = 64;

function readRoom(room) {
  const { choice, mark = null, people = null, caption = null } = room || {};
  const chosen = typeof mark === "string" && typeof people === "string" && CODE.test(mark) && CODE.test(people);
  const text = caption === null || (typeof caption === "string" && Array.from(caption).length <= MAX_CAPTION);
  if (!isWholeNumber(choice) || !text || !(chosen || (mark === null && people === null))) throw new Error("malformed");
  return { choice, mark, people, caption };
}

function readSound(sound) {
  if (sound === undefined) return { music: true, effects: true };
  const { music, effects } = sound || {};
  if (typeof music !== "boolean" || typeof effects !== "boolean") throw new Error("malformed");
  return { music, effects };
}

function readCounts(names, counts) {
  const known = counts !== null && typeof counts === "object" && Object.keys(counts).length === names.length;
  if (!known || !names.every((name) => isWholeNumber(counts[name]))) throw new Error("malformed");
  return Object.fromEntries(names.map((name) => [name, counts[name]]));
}

function readShow(show) {
  const { seed, points = null, cursor = null, first_frame_at = null, plan = null } = show || {};
  const version = plan === null || (typeof plan === "string" && plan !== "" && plan.length <= MAX_VERSION);
  const seeded = typeof seed === "string" && CODE.test(seed);
  if (!seeded || !version || !(first_frame_at === null || isWholeNumber(first_frame_at))) throw new Error("malformed");
  return { seed, points: readCounts(KEYS, points), cursor: readCounts(LEVELS, cursor), first_frame_at, plan };
}

function readPictureRevision({ revision, picture_revision = revision }) {
  if (!isWholeNumber(picture_revision)) throw new Error("malformed");
  return picture_revision;
}

function readOrder(session) {
  const valid =
    session &&
    typeof session === "object" &&
    isWholeNumber(session.id) &&
    isWholeNumber(session.revision) &&
    (session.desired === "on" || session.desired === "off") &&
    typeof session.hidden === "boolean" &&
    typeof session.source === "string" &&
    LOCALES.includes(session.locale);
  if (!valid) throw new Error("malformed");
  const { id, revision, desired, hidden, source, locale } = session;
  const order = { id, revision, desired, hidden, source, locale };
  if (source === "room") return { ...order, room: readRoom(session.room), sound: readSound(session.sound) };
  if (source !== "show") return order;
  return { ...order, sound: readSound(session.sound), picture_revision: readPictureRevision(session), show: readShow(session.show) };
}

function readSession(session) {
  if (session === null) return null;
  const order = readOrder(session);
  if (!isWholeNumber(session.ends_at)) throw new Error("malformed");
  return { ...order, ends_at: session.ends_at };
}

function readDesired(body) {
  if (!body || typeof body !== "object" || typeof body.enabled !== "boolean" || !isWholeNumber(body.now)) {
    throw new Error("malformed");
  }
  if (body.session === undefined) throw new Error("malformed");
  return { enabled: body.enabled, now: body.now, session: readSession(body.session) };
}

function readOutput(body) {
  if (!body || typeof body.url !== "string" || typeof body.key !== "string") throw new Error("malformed");
  return { url: body.url, key: body.key };
}

function createLaravelClient(options) {
  const request = options.fetch || fetch;
  const base = options.appUrl.replace(/\/+$/, "") + "/api/live/internal";

  async function call(method, path, body) {
    const headers = { "X-Live-Secret": options.secret, Accept: "application/json" };
    if (body !== undefined) headers["Content-Type"] = "application/json";
    let status = 0;
    let text = "";
    try {
      const response = await request(base + path, {
        method,
        headers,
        body: body === undefined ? undefined : JSON.stringify(body),
        redirect: "error",
        signal: AbortSignal.timeout(options.timeoutMs || TIMEOUT_MS),
      });
      status = response.status;
      text = await response.text();
    } catch (_) {
      throw new Error("unreachable");
    }
    return { status, text };
  }

  function parse(answer, read) {
    if (answer.status !== 200) throw new Error("status_" + answer.status);
    if (answer.text.length > MAX_ANSWER_BYTES) throw new Error("malformed");
    let body = null;
    try {
      body = JSON.parse(answer.text);
    } catch (_) {
      throw new Error("malformed");
    }
    return read(body);
  }

  return {
    async desired() {
      return parse(await call("GET", "/desired"), readDesired);
    },
    async output(sessionId) {
      return parse(await call("POST", "/sessions/" + sessionId + "/output", {}), readOutput);
    },
    async report(payload) {
      return (await call("POST", "/report", payload)).status;
    },
  };
}

module.exports = { LOCALES, readOrder, createLaravelClient };

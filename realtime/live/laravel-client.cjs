"use strict";

const LOCALES = ["en", "uz", "ru", "de", "es"];
const TIMEOUT_MS = 2000;
const MAX_ANSWER_BYTES = 16384;

function isWholeNumber(value) {
  return Number.isSafeInteger(value) && value >= 0;
}

function readSession(session) {
  if (session === null) return null;
  const valid =
    session &&
    typeof session === "object" &&
    isWholeNumber(session.id) &&
    isWholeNumber(session.revision) &&
    (session.desired === "on" || session.desired === "off") &&
    typeof session.hidden === "boolean" &&
    typeof session.source === "string" &&
    LOCALES.includes(session.locale) &&
    isWholeNumber(session.ends_at);
  if (!valid) throw new Error("malformed");
  const { id, revision, desired, hidden, source, locale, ends_at } = session;
  return { id, revision, desired, hidden, source, locale, ends_at };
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

module.exports = { LOCALES, isWholeNumber, createLaravelClient };

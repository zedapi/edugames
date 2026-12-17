"use strict";

function createLaravelClient(options) {
  const base = String(options.baseUrl || "").replace(/\/+$/, "");
  const secret = String(options.secret || "");
  const timeoutMs = options.timeoutMs || 5000;
  const request = options.fetch || fetch;

  async function call(method, path, body) {
    const response = await request(base + path, {
      method,
      headers: {
        "X-Chess-Secret": secret,
        Accept: "application/json",
        ...(body === undefined ? {} : { "Content-Type": "application/json" }),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: AbortSignal.timeout(timeoutMs),
    });
    let parsed = null;
    try {
      parsed = await response.json();
    } catch (_) {
      parsed = null;
    }
    return { status: response.status, body: parsed };
  }

  return {
    async arenas() {
      const answer = await call("GET", "/api/chess/internal/arenas");
      if (answer.status !== 200 || !answer.body || !Array.isArray(answer.body.arenas)) throw new Error("arenas " + answer.status);
      return answer.body.arenas;
    },
    async standings(arenaId) {
      const answer = await call("GET", "/api/chess/internal/arenas/" + encodeURIComponent(arenaId) + "/standings");
      if (answer.status !== 200 || !answer.body || !Array.isArray(answer.body.rows)) throw new Error("standings " + answer.status);
      return answer.body.rows;
    },
    postResult(payload) {
      return call("POST", "/api/chess/internal/results", payload);
    },
  };
}

module.exports = { createLaravelClient };

"use strict";

const crypto = require("node:crypto");
const http = require("node:http");
const { isWholeNumber } = require("./laravel-client.cjs");

const MAX_BODY_BYTES = 4096;
const MAX_CONNECTIONS = 32;
const TOKEN_MESSAGE = "live-control:v1";

function controlToken(secret) {
  return secret ? crypto.createHmac("sha256", secret).update(TOKEN_MESSAGE).digest("hex") : "";
}

function sameSecret(given, expected) {
  if (typeof given !== "string" || !expected) return false;
  const digest = (value) => crypto.createHash("sha256").update(value).digest();
  return crypto.timingSafeEqual(digest(given), digest(expected));
}

function readCommand(text) {
  let body = null;
  try {
    body = JSON.parse(text);
  } catch (_) {
    return null;
  }
  if (!body || typeof body !== "object") return null;
  if (!isWholeNumber(body.session_id) || !isWholeNumber(body.revision)) return null;
  if (body.desired !== "on" && body.desired !== "off") return null;
  if (typeof body.hidden !== "boolean") return null;
  return { session_id: body.session_id, revision: body.revision, desired: body.desired, hidden: body.hidden };
}

function createControlServer(options) {
  const token = controlToken(options.secret);

  function sendJson(response, status, body) {
    const text = JSON.stringify(body);
    response.writeHead(status, {
      "Content-Type": "application/json",
      "Content-Length": Buffer.byteLength(text),
      "Cache-Control": "no-store",
    });
    response.end(text);
  }

  async function control(request, response) {
    const chunks = [];
    let size = 0;
    for await (const chunk of request.iterator({ destroyOnReturn: false })) {
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        response.setHeader("Connection", "close");
        sendJson(response, 413, { error: "too_large" });
        return;
      }
      chunks.push(chunk);
    }
    const command = readCommand(Buffer.concat(chunks).toString("utf8"));
    if (!command) {
      sendJson(response, 422, { error: "invalid" });
      return;
    }
    const answer = await options.control(command);
    sendJson(response, answer.status, answer.body);
  }

  async function preview(response) {
    const picture = await options.preview();
    if (!picture) {
      sendJson(response, 404, { error: "not_found" });
      return;
    }
    response.writeHead(200, {
      "Content-Type": "image/jpeg",
      "Content-Length": picture.length,
      "Cache-Control": "no-store",
    });
    response.end(picture);
  }

  const server = http.createServer({ connectionsCheckingInterval: 1000 }, async (request, response) => {
    try {
      const route = request.method + " " + request.url;
      if (route === "GET /healthz") {
        sendJson(response, 200, options.health());
        return;
      }
      if (!sameSecret(request.headers["x-live-control"], token)) {
        response.setHeader("Connection", "close");
        sendJson(response, 403, { error: "forbidden" });
        return;
      }
      if (route === "POST /control") await control(request, response);
      else if (route === "GET /preview.jpg") await preview(response);
      else sendJson(response, 404, { error: "not_found" });
    } catch (_) {
      if (response.headersSent) response.destroy();
      else sendJson(response, 500, { error: "failed" });
    }
  });
  server.requestTimeout = 5000;
  server.headersTimeout = 5000;
  server.maxConnections = MAX_CONNECTIONS;
  return server;
}

module.exports = { MAX_BODY_BYTES, MAX_CONNECTIONS, controlToken, createControlServer };

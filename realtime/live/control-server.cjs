"use strict";

const http = require("node:http");
const { createNonceBook, liveKey, signReply, verifyRequest } = require("../lib/live-signing.cjs");
const { readOrder } = require("./laravel-client.cjs");

const MAX_BODY_BYTES = 4096;
const MAX_CONNECTIONS = 32;
const VERSION = 2;
const NOTHING = Buffer.alloc(0);

function readCommand(bytes) {
  try {
    return readOrder(JSON.parse(bytes.toString("utf8")).session);
  } catch (_) {
    return null;
  }
}

async function readBody(request) {
  const chunks = [];
  let size = 0;
  for await (const chunk of request.iterator({ destroyOnReturn: false })) {
    size += chunk.length;
    if (size > MAX_BODY_BYTES) return null;
    chunks.push(chunk);
  }
  return Buffer.concat(chunks);
}

function createControlServer(options) {
  const { now } = options;
  const key = options.secret ? liveKey(options.secret, "live-control:v2") : null;
  const book = createNonceBook(now);

  function send(response, status, type, body, nonce) {
    const headers = { "Content-Type": type, "Content-Length": body.length, "Cache-Control": "no-store" };
    if (nonce) headers["X-Live-Signature"] = signReply(key, { status, nonce, body });
    response.writeHead(status, headers);
    response.end(body);
  }

  function sendJson(response, status, body, nonce) {
    send(response, status, "application/json", Buffer.from(JSON.stringify(body)), nonce);
  }

  function refuse(response, status, error) {
    response.setHeader("Connection", "close");
    sendJson(response, status, { error });
  }

  async function control(body, response, nonce) {
    const command = readCommand(body);
    if (!command) {
      sendJson(response, 422, { error: "invalid" }, nonce);
      return;
    }
    const answer = await options.control(command);
    sendJson(response, answer.status, answer.body, nonce);
  }

  async function preview(response, nonce) {
    const picture = await options.preview();
    if (picture) send(response, 200, "image/jpeg", picture, nonce);
    else sendJson(response, 404, { error: "not_found" }, nonce);
  }

  const server = http.createServer({ connectionsCheckingInterval: 1000 }, async (request, response) => {
    try {
      const route = request.method + " " + request.url;
      if (route === "GET /healthz") {
        sendJson(response, 200, options.health());
        return;
      }
      const body = request.method === "GET" ? NOTHING : await readBody(request);
      if (body === null) {
        refuse(response, 413, "too_large");
        return;
      }
      const call = { method: request.method, path: request.url, headers: request.headers, body };
      if (!key || !verifyRequest(key, book, call, now())) {
        refuse(response, 403, "forbidden");
        return;
      }
      const nonce = request.headers["x-live-nonce"];
      if (route === "POST /control") await control(body, response, nonce);
      else if (route === "GET /preview.jpg") await preview(response, nonce);
      else if (route === "GET /state") sendJson(response, 200, { version: VERSION, ...(await options.state()) }, nonce);
      else sendJson(response, 404, { error: "not_found" }, nonce);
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

module.exports = { MAX_BODY_BYTES, MAX_CONNECTIONS, VERSION, createControlServer };

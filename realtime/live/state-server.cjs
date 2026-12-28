"use strict";

const fs = require("node:fs");
const http = require("node:http");
const path = require("node:path");

const MAX_CONNECTIONS = 32;
const TYPES = {
  ".html": "text/html; charset=utf-8",
  ".js": "text/javascript; charset=utf-8",
  ".mjs": "text/javascript; charset=utf-8",
  ".css": "text/css; charset=utf-8",
  ".json": "application/json; charset=utf-8",
  ".svg": "image/svg+xml",
  ".png": "image/png",
  ".webp": "image/webp",
  ".woff2": "font/woff2",
};
const POLICY =
  "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

function listStageFiles(root) {
  if (!fs.existsSync(path.join(root, "index.html"))) throw new Error("stage_missing");
  const files = new Map();
  const visit = (directory, prefix) => {
    fs.readdirSync(directory, { withFileTypes: true }).forEach((entry) => {
      const location = path.join(directory, entry.name);
      const type = TYPES[path.extname(entry.name)];
      if (entry.name.startsWith(".")) return;
      if (entry.isDirectory()) visit(location, prefix + entry.name + "/");
      else if (entry.isFile() && type) files.set(prefix + entry.name, { type, body: fs.readFileSync(location) });
    });
  };
  visit(root, "/");
  Array.from(files.keys())
    .filter((name) => name.endsWith("/index.html"))
    .forEach((name) => files.set(name.slice(0, -"index.html".length), files.get(name)));
  return files;
}

function createStateServer(options) {
  const files = listStageFiles(options.stageDir);

  const server = http.createServer({ connectionsCheckingInterval: 1000 }, (request, response) => {
    const send = (status, type, body) => {
      response.writeHead(status, {
        "Content-Type": type,
        "Content-Length": Buffer.byteLength(body),
        "Cache-Control": "no-store",
        "Content-Security-Policy": POLICY,
        "Referrer-Policy": "no-referrer",
        "X-Content-Type-Options": "nosniff",
      });
      response.end(body);
    };
    const target = String(request.url).split("?")[0];
    if (request.method !== "GET") return send(405, "text/plain", "");
    if (target === "/state") return send(200, "application/json", JSON.stringify(options.state()));
    const file = files.get(target);
    if (!file) return send(404, "text/plain", "");
    return send(200, file.type, file.body);
  });
  server.requestTimeout = 5000;
  server.headersTimeout = 5000;
  server.maxConnections = MAX_CONNECTIONS;
  return server;
}

module.exports = { MAX_CONNECTIONS, POLICY, listStageFiles, createStateServer };

"use strict";

const http = require("node:http");

const REFUSED_OUTPUT = "rtmps://output.invalid:443/live2";

function createFakeLaravel(options) {
  const calls = { desired: 0, output: 0, reports: [], refused: 0 };
  let session = null;
  let silent = false;

  const server = http.createServer((request, response) => {
    const send = (status, body) => {
      response.writeHead(status, { "Content-Type": "application/json" });
      response.end(JSON.stringify(body));
    };
    let text = "";
    request.on("data", (chunk) => {
      text += chunk;
    });
    request.on("end", () => {
      if (options.page && options.page(request, response, text)) return;
      if (silent) return;
      if (request.headers["x-live-secret"] !== options.secret) {
        calls.refused += 1;
        send(403, {});
        return;
      }
      if (request.url === "/api/live/internal/desired") {
        calls.desired += 1;
        send(200, { enabled: true, now: Date.now(), session });
        return;
      }
      if (request.url === "/api/live/internal/report") {
        const report = JSON.parse(text);
        calls.reports.push(report);
        if (session && report.session_id === session.id && ["ended", "failed"].includes(report.phase)) session = null;
        send(200, {});
        return;
      }
      calls.output += 1;
      if (session && session.desired === "on" && request.url === "/api/live/internal/sessions/" + session.id + "/output") {
        send(200, { url: options.outputUrl || REFUSED_OUTPUT, key: options.key });
      } else send(409, {});
    });
  });

  return {
    calls,
    listen: () => new Promise((resolve) => server.listen(0, "127.0.0.1", () => resolve(server.address().port))),
    close: () => {
      server.closeAllConnections();
      server.close();
    },
    silence(value) {
      silent = value;
    },
    session: () => session,
    set(next) {
      session = next;
    },
    change(fields) {
      session = { ...session, ...fields, revision: session.revision + 1 };
      return session;
    },
  };
}

module.exports = { createFakeLaravel };

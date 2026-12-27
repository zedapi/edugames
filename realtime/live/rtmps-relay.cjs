"use strict";

const net = require("node:net");
const tls = require("node:tls");
const { isOwnSocket } = require("./socket-owner.cjs");

const LOOPBACK = "127.0.0.1";
const HANDSHAKE_MS = 10000;
const ACCEPT_MS = 15000;
const FLUSH_MS = 2000;

function createRelay(options) {
  const { target, onAccepted, onClosed } = options;
  const trusts = options.trusts || isOwnSocket;
  const server = net.createServer({ pauseOnConnect: true });
  let source = null;
  let sink = null;
  let closed = false;
  let joined = false;
  let ended = false;
  let answering = true;
  let forwarded = 0;
  let timer = null;

  function close(reason) {
    if (closed) return;
    closed = true;
    clearTimeout(timer);
    if (source) source.destroy();
    if (sink) sink.destroy();
    onClosed(reason);
    server.close();
  }

  function join() {
    clearTimeout(timer);
    joined = true;
    source.on("data", (chunk) => {
      forwarded += chunk.length;
    });
    source.pipe(sink);
    if (answering) sink.pipe(source);
    else sink.resume();
  }

  function dropAnswers() {
    answering = false;
    if (!joined) return;
    sink.unpipe(source);
    sink.resume();
  }

  function sourceClosed() {
    if (closed) return;
    if (!joined) {
      close("encoder_closed");
      return;
    }
    ended = true;
    dropAnswers();
    sink.end();
    timer = setTimeout(() => close("encoder_closed"), FLUSH_MS);
  }

  function dialPlain() {
    sink = net.connect({ host: target.host, port: target.port });
    sink.once("connect", join);
    sink.on("error", () => close("output_unreachable"));
  }

  function dialSecure() {
    let reached = false;
    let trusted = false;
    sink = tls.connect({
      host: target.host,
      port: target.port,
      servername: options.servername || target.host,
      ca: options.ca,
      rejectUnauthorized: true,
      minVersion: "TLSv1.2",
    });
    sink.once("connect", () => {
      reached = true;
    });
    sink.once("secureConnect", () => {
      if (!sink.authorized) {
        close("tls_refused");
        return;
      }
      trusted = true;
      join();
    });
    sink.on("error", () => close(trusted ? "output_closed" : reached ? "tls_refused" : "output_unreachable"));
  }

  server.on("error", () => close("relay_failed"));
  server.on("connection", (socket) => {
    if (source || closed || !trusts(socket)) {
      socket.destroy();
      return;
    }
    source = socket;
    clearTimeout(timer);
    timer = setTimeout(() => close("output_timeout"), HANDSHAKE_MS);
    source.on("error", () => {});
    source.on("end", () => {
      ended = true;
    });
    source.on("close", sourceClosed);
    onAccepted();
    if (target.tls) dialSecure();
    else dialPlain();
    sink.on("close", () => close(ended ? "encoder_closed" : "output_closed"));
  });

  return {
    listen() {
      return new Promise((resolve, reject) => {
        server.once("error", reject);
        server.listen(0, LOOPBACK, () => {
          server.removeListener("error", reject);
          timer = setTimeout(() => close("encoder_silent"), ACCEPT_MS);
          resolve(server.address().port);
        });
      });
    },
    cut: () => close("cut"),
    closed: () => closed,
    dropAnswers,
    forwarded: () => forwarded,
  };
}

module.exports = { createRelay };

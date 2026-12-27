"use strict";

const path = require("node:path");

const HOSTS = ["a.rtmps.youtube.com", "b.rtmps.youtube.com"];
const QUERIES = ["", "?backup=1"];
const KEY = /^[A-Za-z0-9_-]{8,128}$/;
const LOOPBACK = "127.0.0.1";

function readOutputUrl(value) {
  if (!URL.canParse(value)) throw new Error("output_refused");
  const url = new URL(value);
  const port = Number(url.port || 443);
  const allowed =
    url.protocol === "rtmps:" &&
    HOSTS.includes(url.hostname) &&
    port === 443 &&
    url.pathname === "/live2" &&
    QUERIES.includes(url.search) &&
    !url.username &&
    !url.password &&
    !url.hash;
  if (!allowed) throw new Error("output_refused");
  return { kind: "relay", tls: true, host: url.hostname, port, tcUrl: url.href, app: url.pathname + url.search };
}

function readTestOutput(value) {
  if (path.isAbsolute(value)) return { kind: "file", path: path.normalize(value) };
  if (!URL.canParse(value)) throw new Error("output_refused");
  const url = new URL(value);
  const tls = url.protocol === "rtmps:";
  if ((!tls && url.protocol !== "rtmp:") || url.hostname !== LOOPBACK || !url.port) throw new Error("output_refused");
  return { kind: "relay", tls, host: LOOPBACK, port: Number(url.port), tcUrl: url.href, app: url.pathname };
}

function readKey(value) {
  if (!KEY.test(value)) throw new Error("output_refused");
  return value;
}

module.exports = { readOutputUrl, readTestOutput, readKey };

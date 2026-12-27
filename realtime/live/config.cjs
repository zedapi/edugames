"use strict";

const path = require("node:path");
const { readTestOutput } = require("./output-target.cjs");

const MIN_SECRET = 32;
const LOOPBACK = ["127.0.0.1", "localhost", "[::1]"];

function fail(message) {
  throw new Error(message);
}

function readPort(value, fallback, name) {
  const port = value === undefined || value === "" ? fallback : Number(value);
  if (!Number.isInteger(port) || port < 0 || port > 65535) fail(name + " is not a port");
  return port;
}

function readAppUrl(value) {
  if (!URL.canParse(value || "")) fail("LIVE_APP_URL must be https or a loopback address");
  const url = new URL(value);
  const loopback = url.protocol === "http:" && LOOPBACK.includes(url.hostname);
  if (url.protocol !== "https:" && !loopback) fail("LIVE_APP_URL must be https or a loopback address");
  return url.origin + url.pathname.replace(/\/+$/, "");
}

function readPath(value, name) {
  if (!value || !path.isAbsolute(value)) fail(name + " must be an absolute path");
  return path.normalize(value);
}

function loadConfig(env) {
  const production = env.NODE_ENV === "production" || env.APP_ENV === "production";
  const secret = String(env.LIVE_BROADCAST_SECRET || "").trim();
  if (secret.length < MIN_SECRET) fail("LIVE_BROADCAST_SECRET is missing or shorter than 32 characters");
  const display = env.LIVE_DISPLAY || ":97";
  if (!/^:\d{1,4}$/.test(display)) fail("LIVE_DISPLAY is not a display number");
  if (production && (env.LIVE_TEST_OUTPUT || env.LIVE_TEST_NO_SANDBOX)) fail("LIVE_TEST_* is not allowed in production");
  const runtimeDir = readPath(env.LIVE_RUNTIME_DIR, "LIVE_RUNTIME_DIR");
  if (runtimeDir === "/") fail("LIVE_RUNTIME_DIR must not be the root directory");

  return {
    secret,
    appUrl: readAppUrl(env.LIVE_APP_URL || env.APP_URL),
    stagePort: readPort(env.LIVE_STAGE_PORT, 3400, "LIVE_STAGE_PORT"),
    controlPort: readPort(env.LIVE_CONTROL_PORT, 3401, "LIVE_CONTROL_PORT"),
    display,
    chromiumPath: readPath(env.LIVE_CHROMIUM_PATH, "LIVE_CHROMIUM_PATH"),
    runtimeDir,
    testOutput: env.LIVE_TEST_OUTPUT ? readTestOutput(env.LIVE_TEST_OUTPUT) : null,
    noSandbox: env.LIVE_TEST_NO_SANDBOX === "1",
  };
}

module.exports = { loadConfig };

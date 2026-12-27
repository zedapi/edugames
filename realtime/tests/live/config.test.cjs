"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { loadConfig } = require("../../live/config.cjs");
const { readKey, readOutputUrl, readTestOutput } = require("../../live/output-target.cjs");

const ENV = {
  LIVE_BROADCAST_SECRET: "f".repeat(32),
  APP_URL: "https://example.test/",
  LIVE_CHROMIUM_PATH: "/opt/chrome",
  LIVE_RUNTIME_DIR: "/run/live",
};
const load = (changes) => loadConfig({ ...ENV, ...changes });

test("defaults follow the contract", () => {
  const config = load();
  assert.deepEqual(
    [config.appUrl, config.stagePort, config.controlPort, config.display, config.testOutput, config.noSandbox],
    ["https://example.test", 3400, 3401, ":97", null, false],
  );
});

test("a missing or unusable value refuses the start", () => {
  const cases = {
    LIVE_APP_URL: { APP_URL: "http://example.test" },
    LIVE_STAGE_PORT: { LIVE_STAGE_PORT: "34x" },
    LIVE_CONTROL_PORT: { LIVE_CONTROL_PORT: "70000" },
    LIVE_DISPLAY: { LIVE_DISPLAY: "97; true" },
    LIVE_CHROMIUM_PATH: { LIVE_CHROMIUM_PATH: "" },
    LIVE_RUNTIME_DIR: { LIVE_RUNTIME_DIR: "run" },
  };
  Object.entries(cases).forEach(([name, changes]) => {
    assert.throws(() => load(changes), (error) => error.message.startsWith(name + " "), name);
  });
  assert.equal(load({ LIVE_APP_URL: "http://127.0.0.1:8000" }).appUrl, "http://127.0.0.1:8000");
});

test("a secret under 32 characters after trimming refuses the start and is not printed", () => {
  const short = "k".repeat(31);
  [undefined, "", short, " " + short + " "].forEach((value) => {
    assert.throws(
      () => load({ LIVE_BROADCAST_SECRET: value }),
      (error) => error.message === "LIVE_BROADCAST_SECRET is missing or shorter than 32 characters",
    );
  });
  assert.equal(load({ LIVE_BROADCAST_SECRET: " " + short + "k " }).secret, short + "k");
});

test("the test hooks refuse to start in production", () => {
  [{ NODE_ENV: "production" }, { APP_ENV: "production" }].forEach((production) => {
    assert.throws(() => load({ ...production, LIVE_TEST_OUTPUT: "/tmp/out.flv" }), /not allowed in production/);
    assert.throws(() => load({ ...production, LIVE_TEST_NO_SANDBOX: "1" }), /not allowed in production/);
    assert.equal(load(production).noSandbox, false);
  });
  assert.equal(load({ LIVE_TEST_OUTPUT: "/tmp/out.flv" }).testOutput.kind, "file");
});

test("only the two YouTube hosts over RTMPS are accepted", () => {
  assert.equal(readOutputUrl("rtmps://a.rtmps.youtube.com:443/live2").host, "a.rtmps.youtube.com");
  assert.equal(readOutputUrl("rtmps://b.rtmps.youtube.com/live2?backup=1").app, "/live2?backup=1");
  [
    "",
    "rtmp://a.rtmps.youtube.com:443/live2",
    "rtmps://a.rtmps.youtube.com.example.test/live2",
    "rtmps://example.test:443/live2",
    "rtmps://a.rtmps.youtube.com:8443/live2",
    "rtmps://a.rtmps.youtube.com:443/other",
    "rtmps://user@a.rtmps.youtube.com:443/live2",
    "rtmps://127.0.0.1:443/live2",
  ].forEach((url) => assert.throws(() => readOutputUrl(url), /output_refused/, url));
});

test("the test output stays on this machine", () => {
  assert.equal(readTestOutput("rtmp://127.0.0.1:1935/live2").tls, false);
  ["rtmp://example.test:1935/live2", "rtmps://a.rtmps.youtube.com:443/live2", "http://127.0.0.1:80/", "out.flv"].forEach((value) =>
    assert.throws(() => readTestOutput(value), /output_refused/, value),
  );
});

test("a key that could add a line to the preset is refused", () => {
  assert.equal(readKey("abcd-efgh-ijkl-mnop"), "abcd-efgh-ijkl-mnop");
  ["", "short", "abcd-efgh\nrtmp_tcurl=x", "abcd efgh ijkl"].forEach((key) => assert.throws(() => readKey(key), /output_refused/));
});

test("the keys of a real match are optional and take host names only", () => {
  assert.deepEqual([load().gamePort, load().pageHosts], [0, []]);
  const config = load({ LIVE_GAME_PORT: "3100", LIVE_PAGE_HOSTS: " CDN.example.test, a.example.test," });
  assert.deepEqual([config.gamePort, config.pageHosts], [3100, ["cdn.example.test", "a.example.test"]]);
  ["127.0.0.1", "localhost", "x.localhost", "*.example.test", "https://example.test", "a.test, MAP * 1.1.1.1", "a.test:80", "[::1]", "*"].forEach(
    (value) => assert.throws(() => load({ LIVE_PAGE_HOSTS: value }), /^Error: LIVE_PAGE_HOSTS /, value),
  );
});

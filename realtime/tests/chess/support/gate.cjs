"use strict";

const { spawnSync } = require("node:child_process");
const base = require("node:test");

const probe = spawnSync("redis-server", ["--version"], { stdio: "ignore" });
const available = !probe.error && probe.status === 0;
const reason = "redis-server is not installed on this host";

function gated(name, options, fn) {
  if (typeof options === "function") return base(name, available ? {} : { skip: reason }, options);
  return base(name, available ? options : { ...options, skip: reason }, fn);
}

module.exports = { test: gated, available };

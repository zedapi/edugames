"use strict";

const EventEmitter = require("events");
const Module = require("module");

class FakeReadyRedis extends EventEmitter {
  duplicate() {
    return new FakeReadyRedis();
  }

  async connect() {}

  psubscribe() {}

  subscribe() {}

  async quit() {}
}

const originalLoad = Module._load;

Module._load = function (request, parent, isMain) {
  if (request === "ioredis") {
    return FakeReadyRedis;
  }

  return originalLoad.call(this, request, parent, isMain);
};

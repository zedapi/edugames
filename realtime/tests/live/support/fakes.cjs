"use strict";

const { EventEmitter } = require("node:events");
const { PassThrough } = require("node:stream");
const { FRAME_BYTES, encodeCode, paintStrip } = require("../../../live/frame-code.cjs");

function createClock() {
  let wall = 1798350000000;
  let steady = 1000;
  return {
    now: () => wall,
    mono: () => steady,
    pass(ms) {
      wall += ms;
      steady += ms;
    },
    setWall(ms) {
      wall += ms;
    },
  };
}

function createChild(pid) {
  const child = new EventEmitter();
  child.pid = pid;
  child.exitCode = null;
  child.signalCode = null;
  child.stdin = new PassThrough();
  child.stdin.resume();
  child.stdout = new PassThrough();
  child.stderr = new PassThrough();
  child.stdio = [child.stdin, child.stdout, child.stderr, new PassThrough(), new PassThrough()];
  child.stdio[4].resume();
  child.leave = (code = 0) => {
    child.exitCode = code;
    child.emit("exit", code, null);
    child.emit("close", code, null);
  };
  return child;
}

function createSpawn() {
  const calls = [];
  const spawn = (command, args, options) => {
    const child = createChild(5000000 + calls.length);
    calls.push({ command, args, options, child });
    return child;
  };
  spawn.calls = calls;
  spawn.named = (name) => calls.filter((call) => call.command.endsWith(name));
  return spawn;
}

function gameFrame(fields) {
  const frame = Buffer.alloc(FRAME_BYTES, 200);
  paintStrip(frame, encodeCode({ generation: 1, scene: 1, revision: 1, ...fields }));
  return frame;
}

function holdWrites(socket) {
  const write = socket._write.bind(socket);
  const waiting = [];
  let open = false;
  const pass = (step) => setTimeout(step, 5);
  socket._writev = null;
  socket._write = (chunk, encoding, done) => {
    const step = () => write(chunk, encoding, done);
    if (open) pass(step);
    else waiting.push(step);
  };
  return () => {
    open = true;
    waiting.splice(0).forEach(pass);
  };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

module.exports = { createClock, createChild, createSpawn, gameFrame, holdWrites, settle };

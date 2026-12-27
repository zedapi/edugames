"use strict";

const ANSWER_MS = 5000;
const MAX_MESSAGE_BYTES = 4 * 1024 * 1024;

function createBrowserPipe(options) {
  const { input, output, onEvent, onBroken } = options;
  const waiting = new Map();
  let rest = [];
  let size = 0;
  let last = 0;
  let closed = false;

  function close() {
    if (closed) return;
    closed = true;
    waiting.forEach(({ reject, timer }) => {
      clearTimeout(timer);
      reject(new Error("browser_gone"));
    });
    waiting.clear();
  }

  function breakOff() {
    if (closed) return;
    close();
    onBroken();
  }

  function receive(text) {
    let message = null;
    try {
      message = JSON.parse(text);
    } catch (_) {
      breakOff();
      return;
    }
    const call = waiting.get(message.id);
    if (!call) {
      if (message.method) onEvent(message);
      return;
    }
    waiting.delete(message.id);
    clearTimeout(call.timer);
    if (message.error) call.reject(new Error("browser_refused"));
    else call.resolve(message.result);
  }

  input.on("error", breakOff);
  output.on("error", breakOff);
  output.on("data", (chunk) => {
    let from = 0;
    for (let end = chunk.indexOf(0); end >= 0 && !closed; end = chunk.indexOf(0, from)) {
      const text = Buffer.concat([...rest, chunk.subarray(from, end)]).toString("utf8");
      rest = [];
      size = 0;
      from = end + 1;
      receive(text);
    }
    rest.push(chunk.subarray(from));
    size += chunk.length - from;
    if (size > MAX_MESSAGE_BYTES) breakOff();
  });

  return {
    close,
    send(method, params = {}, sessionId, limit = ANSWER_MS) {
      if (closed) return Promise.reject(new Error("browser_gone"));
      last += 1;
      const id = last;
      return new Promise((resolve, reject) => {
        const timer = setTimeout(() => {
          waiting.delete(id);
          reject(new Error("browser_silent"));
        }, limit);
        waiting.set(id, { resolve, reject, timer });
        input.write(JSON.stringify({ id, method, params, sessionId }) + "\0");
      });
    },
  };
}

module.exports = { createBrowserPipe };

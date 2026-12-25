"use strict";

function messageOf(error) {
  try {
    return String(error && error.message ? error.message : error);
  } catch (_) {
    return "unknown error";
  }
}

function createSocketHandler({ log, failure }) {
  return function on(socket, event, handler) {
    socket.on(event, async (...args) => {
      const ack = typeof args[args.length - 1] === "function" ? args.pop() : null;
      let answered = false;
      const reply = (response) => {
        if (!ack || answered) return;
        answered = true;
        ack(response);
      };
      try {
        await handler(args[0], reply);
      } catch (error) {
        try {
          log(event, messageOf(error));
        } catch (_) {}
        try {
          reply({ ...failure });
        } catch (_) {}
      }
    });
  };
}

module.exports = { createSocketHandler };

"use strict";

const HIDDEN = "[hidden]";

function createLog(options) {
  const secrets = new Map();
  const { now, write } = options;

  function redact(text) {
    let clean = String(text);
    secrets.forEach((until, secret) => {
      if (now() >= until) secrets.delete(secret);
      else clean = clean.split(secret).join(HIDDEN);
    });
    return clean;
  }

  return {
    hide(secret, ms = Infinity) {
      if (secret) secrets.set(secret, now() + ms);
    },
    redact,
    event(name, fields) {
      write(redact(JSON.stringify({ at: new Date(now()).toISOString(), event: name, ...fields })) + "\n");
    },
  };
}

module.exports = { createLog };

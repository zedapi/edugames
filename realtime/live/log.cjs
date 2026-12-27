"use strict";

const HIDDEN = "[hidden]";

function createLog(options) {
  const secrets = new Set();
  const write = options.write;

  function redact(text) {
    let clean = String(text);
    secrets.forEach((secret) => {
      clean = clean.split(secret).join(HIDDEN);
    });
    return clean;
  }

  return {
    hide(secret) {
      if (secret) secrets.add(secret);
    },
    redact,
    event(name, fields) {
      write(redact(JSON.stringify({ at: new Date(options.now()).toISOString(), event: name, ...fields })) + "\n");
    },
  };
}

module.exports = { createLog };

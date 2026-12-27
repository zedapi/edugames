"use strict";

const { FRAME_BYTES, eraseStrip } = require("./frame-code.cjs");
const { cardArgs, childEnv } = require("./processes.cjs");

function buildCard(options) {
  return new Promise((resolve, reject) => {
    const refuse = () => reject(new Error("card_unavailable"));
    const child = options.spawn("ffmpeg", cardArgs(options.source), {
      env: childEnv(),
      stdio: ["ignore", "pipe", "ignore"],
    });
    const chunks = [];
    let size = 0;
    child.stdout.on("data", (chunk) => {
      size += chunk.length;
      if (size <= FRAME_BYTES) chunks.push(chunk);
    });
    child.on("error", refuse);
    child.on("close", (code) => {
      if (code !== 0 || size !== FRAME_BYTES) {
        refuse();
        return;
      }
      const card = Buffer.concat(chunks);
      eraseStrip(card);
      resolve(card);
    });
  });
}

module.exports = { buildCard };

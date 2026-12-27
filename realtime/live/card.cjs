"use strict";

const path = require("node:path");
const { FRAME_BYTES, coverStrip, eraseStrip } = require("./frame-code.cjs");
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
      options.whole ? coverStrip(card) : eraseStrip(card);
      resolve(card);
    });
  });
}

async function buildWaiting(options) {
  const { fs, directory, locales, log, spawn } = options;
  const pictures = {};
  await Promise.all(
    locales.map(async (locale) => {
      const source = path.join(directory, locale + ".png");
      if (!fs.existsSync(source)) return;
      pictures[locale] = await buildCard({ spawn, source, whole: true }).catch(() => undefined);
    }),
  );
  const missing = locales.filter((locale) => !pictures[locale]);
  if (missing.length) log.event("waiting_missing", { locales: missing });
  return pictures;
}

module.exports = { buildCard, buildWaiting };

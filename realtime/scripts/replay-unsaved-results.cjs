"use strict";

const path = require("path");
const fs = require("fs");
const dotenv = require("dotenv");
const mysql = require("mysql2/promise");
const { dbConfigFromEnv, storeQuizResult } = require("../lib/quiz-result-store.cjs");
const { storeGameResult } = require("../lib/game-result-store.cjs");
const { replayDeadLetters } = require("../lib/result-dead-letter.cjs");

const envPath = process.env.ONLINE_QUIZ_ENV ? path.resolve(process.env.ONLINE_QUIZ_ENV) : path.resolve(process.cwd(), ".env");
if (fs.existsSync(envPath)) dotenv.config({ path: envPath, override: false, quiet: true });

const logs = path.resolve(__dirname, "..", "..", "storage", "logs");
const option = (name, fallback) => {
  const arg = process.argv.slice(2).find((value) => value.startsWith("--" + name + "="));
  return arg ? path.resolve(arg.slice(name.length + 3)) : fallback;
};
const targets = [
  { file: option("quiz-file", path.join(logs, "online-quiz-unsaved.jsonl")), store: storeQuizResult },
  { file: option("game-file", path.join(logs, "online-game-unsaved.jsonl")), store: storeGameResult },
];
const connect = () => mysql.createConnection({ ...dbConfigFromEnv(process.env), charset: "utf8mb4" });

for (const target of targets) {
  const dir = path.dirname(target.file);
  const owner = fs.existsSync(dir) ? fs.statSync(dir).uid : null;
  if (owner !== null && owner !== process.getuid()) {
    process.stderr.write(
      "[realtime:replay] " +
        dir +
        " belongs to uid " +
        owner +
        "; run this as that user (runuser -u www) so the files it rewrites stay writable by the realtime units\n",
    );
    process.exit(2);
  }
}

(async () => {
  let incomplete = false;
  for (const target of targets) {
    const summary = await replayDeadLetters(target.file, connect, target.store);
    process.stdout.write(JSON.stringify({ file: target.file, ...summary }) + "\n");
    if (summary.failed > 0 || summary.invalid > 0) incomplete = true;
  }
  process.exit(incomplete ? 1 : 0);
})().catch((err) => {
  process.stderr.write("[realtime:replay] " + String(err && err.message ? err.message : err) + "\n");
  process.exit(1);
});

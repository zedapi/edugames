import { createRequire } from "node:module";
import path from "node:path";
import { fileURLToPath } from "node:url";

const require = createRequire(import.meta.url);
const here = path.dirname(fileURLToPath(import.meta.url));
const { startStack } = require(path.join(here, "support/harness.cjs"));
const { Chess } = require("chess.js");

const CLIENTS = Number(process.env.CHESS_LOAD_CLIENTS || 200);
const PLIES = Number(process.env.CHESS_LOAD_PLIES || 50);
const P95_LIMIT_MS = Number(process.env.CHESS_LOAD_P95_MS || 150);

function seeded(seed) {
  let state = seed >>> 0;
  return () => {
    state = (state * 1664525 + 1013904223) >>> 0;
    return state / 4294967296;
  };
}

function percentile(sorted, fraction) {
  return sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * fraction))];
}

const stack = await startStack();
let failed = false;
try {
  const clients = [];
  for (let uid = 1; uid <= CLIENTS; uid += 1) clients.push(await stack.connect(uid));
  const connected = clients.length;

  for (const client of clients) await client.data("queue:join", { control: "5+3" });
  await Promise.all(clients.map((client) => client.waitFor("game:start", null, 20000)));

  const games = new Map();
  for (const client of clients) {
    const id = client.all("game:start")[0].id;
    const state = await client.data("game:sync", { id });
    let game = games.get(id);
    if (!game) {
      game = { id, clients: {} };
      games.set(id, game);
    }
    game.clients[state.you] = client;
  }

  const roundTrips = [];
  let moves = 0;
  let refused = 0;
  const finals = [];

  async function run(game, index) {
    const random = seeded(index + 1);
    const chess = new Chess();
    const sent = [];
    for (let ply = 0; ply < PLIES && !chess.isGameOver(); ply += 1) {
      const color = ply % 2 === 0 ? "white" : "black";
      const options = chess.moves({ verbose: true });
      const pick = options[Math.floor(random() * options.length)];
      const uci = pick.from + pick.to + (pick.promotion || "");
      const started = performance.now();
      const answer = await game.clients[color].call("game:move", { id: game.id, ply, uci });
      roundTrips.push(performance.now() - started);
      if (!answer.ok) {
        refused += 1;
        break;
      }
      moves += 1;
      sent.push(pick.lan);
      chess.move(pick);
      await new Promise((resolve) => setTimeout(resolve, 40 + random() * 80));
    }
    finals.push({ game, fen: chess.fen(), sent });
  }

  const began = performance.now();
  await Promise.all(Array.from(games.values()).map((game, index) => run(game, index)));
  const elapsed = performance.now() - began;

  await new Promise((resolve) => setTimeout(resolve, 500));
  let lost = 0;
  let divergent = 0;
  for (const { game, fen, sent } of finals) {
    for (const color of ["white", "black"]) {
      const client = game.clients[color];
      const seen = client.all("game:move").filter((body) => body.id === game.id).map((body) => body.uci);
      if (seen.join(" ") !== sent.join(" ")) lost += 1;
      const state = await client.data("game:sync", { id: game.id });
      if (state.fen !== fen) divergent += 1;
    }
  }

  roundTrips.sort((a, b) => a - b);
  const report = {
    clients: connected,
    games: games.size,
    moves,
    refused,
    seconds: Number((elapsed / 1000).toFixed(1)),
    movesPerSecond: Number((moves / (elapsed / 1000)).toFixed(0)),
    p50Ms: Number(percentile(roundTrips, 0.5).toFixed(1)),
    p95Ms: Number(percentile(roundTrips, 0.95).toFixed(1)),
    p99Ms: Number(percentile(roundTrips, 0.99).toFixed(1)),
    maxMs: Number(roundTrips[roundTrips.length - 1].toFixed(1)),
    sideViewsMissingAMove: lost,
    sideViewsDivergent: divergent,
  };
  console.log(JSON.stringify(report));
  if (report.p95Ms >= P95_LIMIT_MS || lost > 0 || divergent > 0 || refused > 0 || games.size !== CLIENTS / 2) failed = true;
} finally {
  await stack.cleanup();
}
process.exit(failed ? 1 : 0);

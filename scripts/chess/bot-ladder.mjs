import {spawn} from 'node:child_process';
import {copyFileSync, mkdtempSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createInterface} from 'node:readline';
import {Chess} from 'chess.js';
import {createEngine} from '../../resources/chess/engine.js';
import {chooseMove, levelConfig, mulberry32, LEVELS} from '../../resources/chess/bot-policy.js';

function option(name, fallback) {
    const flag = process.argv.find((argument) => argument.startsWith(`--${name}=`));
    return flag ? flag.slice(name.length + 3) : fallback;
}

if (!LEVELS.some((entry) => entry.level === 0)) {
    LEVELS.push({level: 0, depth: 1, multipv: 1, randomMove: 1, scale: 0, movetime: null});
}

const overrides = option('config', '');
if (overrides) {
    JSON.parse(overrides).forEach((entry) => Object.assign(levelConfig(entry.level), entry));
}

const here = dirname(fileURLToPath(import.meta.url));
const engineDir = join(here, '../../public/assets/chess/engine/19.0.1');
const MAX_PLIES = 300;

function createProcessWorker() {
    const dir = mkdtempSync(join(tmpdir(), 'chess-engine-'));
    copyFileSync(join(engineDir, 'stockfish-19-lite-single.js'), join(dir, 'stockfish-19-lite-single.cjs'));
    copyFileSync(join(engineDir, 'stockfish-19-lite-single.wasm'), join(dir, 'stockfish-19-lite-single.wasm'));
    const child = spawn(process.execPath, [join(dir, 'stockfish-19-lite-single.cjs')], {stdio: ['pipe', 'pipe', 'ignore']});
    const worker = {
        onmessage: null,
        onerror: null,
        postMessage(command) {
            if (typeof command === 'string') {
                child.stdin.write(`${command}\n`);
            }
        },
        terminate() {
            child.kill();
        },
    };
    createInterface({input: child.stdout}).on('line', (line) => {
        if (worker.onmessage) {
            worker.onmessage({data: line});
        }
    });
    return worker;
}

async function playGame({engine, high, low, highIsWhite, seed}) {
    const random = mulberry32(seed);
    const chess = new Chess();
    const moves = [];
    await engine.analyse({depth: 1, multipv: 1, newGame: true});
    while (!chess.isGameOver() && moves.length < MAX_PLIES) {
        const whiteToMove = chess.turn() === 'w';
        const level = whiteToMove === highIsWhite ? high : low;
        const config = levelConfig(level);
        const legal = chess.moves({verbose: true}).map((move) => move.lan);
        const {lines} = await engine.analyse({
            moves,
            depth: config.depth,
            multipv: Math.min(config.multipv, legal.length),
            movetime: config.movetime,
        });
        const uci = chooseMove({level, lines, legalMoves: legal, random});
        chess.move({from: uci.slice(0, 2), to: uci.slice(2, 4), promotion: uci.slice(4, 5) || undefined});
        moves.push(uci);
    }
    if (chess.isCheckmate()) {
        const winnerIsWhite = chess.turn() === 'b';
        return winnerIsWhite === highIsWhite ? 1 : 0;
    }
    return 0.5;
}

async function runWorker() {
    const high = Number(option('high'));
    const low = Number(option('low'));
    const seed = Number(option('seed', 1));
    const indexes = option('indexes').split(',').map(Number);
    const engine = createEngine({createWorker: createProcessWorker});
    const results = [];
    for (const index of indexes) {
        const score = await playGame({engine, high, low, highIsWhite: index % 2 === 0, seed: seed * 100000 + high * 1000 + index});
        results.push(score);
        process.stdout.write(`${JSON.stringify({index, score})}\n`);
    }
    engine.destroy();
    process.exit(0);
}

function runStep(high, games, seed, workers) {
    const low = high - 1;
    const groups = Array.from({length: workers}, () => []);
    for (let index = 0; index < games; index += 1) {
        groups[index % workers].push(index);
    }
    return new Promise((resolve) => {
        const scores = [];
        let running = 0;
        groups.filter((group) => group.length > 0).forEach((group) => {
            running += 1;
            const child = spawn(process.execPath, [
                fileURLToPath(import.meta.url),
                '--worker=1',
                `--high=${high}`,
                `--low=${low}`,
                `--seed=${seed}`,
                `--indexes=${group.join(',')}`,
                `--config=${overrides}`,
            ], {stdio: ['ignore', 'pipe', 'inherit']});
            createInterface({input: child.stdout}).on('line', (line) => {
                scores.push(JSON.parse(line).score);
            });
            child.on('exit', () => {
                running -= 1;
                if (running === 0) {
                    resolve(scores);
                }
            });
        });
    });
}

async function main() {
    const games = Number(option('games', 200));
    const seed = Number(option('seed', 1));
    const workers = Number(option('workers', 8));
    const steps = option('levels', '1,2,3,4,5,6').split(',').map(Number);
    const gamesWithTop = Number(option('games6', games));
    const minimum = Number(option('min', 70));
    const maximum = Number(option('max', 95));
    const firstMinimum = Number(option('min1', 65));
    const firstMaximum = Number(option('max1', 90));
    let failed = false;
    for (const high of steps) {
        const stepGames = high === 6 ? gamesWithTop : games;
        const scores = await runStep(high, stepGames, seed, workers);
        const lower = high === 1 ? firstMinimum : minimum;
        const upper = high === 1 ? firstMaximum : maximum;
        const total = scores.reduce((sum, score) => sum + score, 0);
        const wins = scores.filter((score) => score === 1).length;
        const draws = scores.filter((score) => score === 0.5).length;
        const percent = (100 * total) / scores.length;
        const ok = scores.length === stepGames && percent >= lower && percent <= upper;
        failed = failed || !ok;
        process.stdout.write(`level ${high} vs ${high === 1 ? 'random' : high - 1}: games ${scores.length}, wins ${wins}, draws ${draws}, score ${percent.toFixed(1)}%, ${ok ? 'ok' : 'out of range'}\n`);
    }
    process.exit(failed ? 1 : 0);
}

if (option('worker')) {
    runWorker();
} else {
    main();
}

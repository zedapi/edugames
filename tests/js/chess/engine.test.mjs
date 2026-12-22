import {test} from 'node:test';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {copyFileSync, mkdtempSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname, join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createInterface} from 'node:readline';
import {createEngine} from '../../../resources/chess/engine.js';
import {ANALYSIS, levelConfig} from '../../../resources/chess/bot-policy.js';

globalThis.MessageChannel = undefined;

const FEN = 'r1bq1rk1/pp2ppbp/2np1np1/2p5/2P1P3/2N2N1P/PPBP1PP1/R1BQ1RK1 w - - 0 9';
const engineDir = join(dirname(fileURLToPath(import.meta.url)), '../../../public/assets/chess/engine/19.0.1');

function stubWorker(respond) {
    const sent = [];
    const worker = {
        sent,
        terminated: 0,
        onmessage: null,
        onerror: null,
        postMessage(command) {
            if (typeof command !== 'string') {
                return;
            }
            sent.push(command);
            respond(command, (text) => queueMicrotask(() => worker.onmessage({data: text})));
        },
        terminate() {
            worker.terminated += 1;
        },
    };
    return worker;
}

function healthyRespond(command, emit) {
    if (command === 'uci') {
        emit('uciok');
        return;
    }
    if (command === 'isready') {
        emit('readyok');
        return;
    }
    if (command.startsWith('go')) {
        emit('info depth 12 seldepth 14 multipv 1 score cp 24 nodes 1000 pv e2e4 e7e5');
        emit('bestmove e2e4 ponder e7e5');
    }
}

function silentRespond(command, emit) {
    if (command === 'uci') {
        emit('uciok');
    }
    if (command === 'isready') {
        emit('readyok');
    }
}

function lateAnswerRespond() {
    let goes = 0;
    let owed = false;
    const answerOwed = (emit) => {
        if (!owed) {
            return;
        }
        owed = false;
        emit('bestmove a2a3');
    };
    return (command, emit) => {
        if (command === 'uci') {
            emit('uciok');
            return;
        }
        if (command === 'isready') {
            emit('readyok');
            return;
        }
        if (command === 'stop') {
            answerOwed(emit);
            return;
        }
        if (command.startsWith('go')) {
            goes += 1;
            if (goes === 1) {
                owed = true;
                return;
            }
            answerOwed(emit);
            emit('info depth 10 seldepth 12 multipv 1 score cp 15 nodes 500 pv e2e4 e7e5');
            emit('bestmove e2e4 ponder e7e5');
        }
    };
}

function processWorker() {
    const dir = mkdtempSync(join(tmpdir(), 'chess-engine-test-'));
    copyFileSync(join(engineDir, 'stockfish-19-lite-single.js'), join(dir, 'stockfish-19-lite-single.cjs'));
    copyFileSync(join(engineDir, 'stockfish-19-lite-single.wasm'), join(dir, 'stockfish-19-lite-single.wasm'));
    const child = spawn(process.execPath, [join(dir, 'stockfish-19-lite-single.cjs')], {stdio: ['pipe', 'pipe', 'ignore']});
    child.stdin.on('error', () => {});
    const sent = [];
    const received = [];
    const worker = {
        sent,
        received,
        onmessage: null,
        onerror: null,
        postMessage(command) {
            if (typeof command === 'string') {
                sent.push(command);
                child.stdin.write(`${command}\n`);
            }
        },
        terminate() {
            child.kill();
        },
    };
    createInterface({input: child.stdout}).on('line', (line) => {
        received.push(line);
        if (worker.onmessage) {
            worker.onmessage({data: line});
        }
    });
    return worker;
}

test('go carries only the limits it was given and MultiPV only with a number', async () => {
    const worker = stubWorker(healthyRespond);
    const engine = createEngine({createWorker: () => worker});
    await engine.analyse({fen: FEN, depth: 12, multipv: 3, movetime: 500});
    await engine.analyse({fen: FEN, movetime: 300});
    await engine.analyse({fen: FEN, depth: 4});
    await engine.analyse({fen: FEN, multipv: Math.min(undefined, 20)});
    const go = worker.sent.filter((command) => command.startsWith('go'));
    const options = worker.sent.filter((command) => command.startsWith('setoption name MultiPV'));
    assert.deepEqual(go, ['go depth 12 movetime 500', 'go movetime 300', 'go depth 4', 'go']);
    assert.deepEqual(options, ['setoption name MultiPV value 3']);
});

test('no caller sends undefined or NaN in any UCI command', async () => {
    const worker = stubWorker(healthyRespond);
    const engine = createEngine({createWorker: () => worker});
    const row = {...levelConfig(5), depth: undefined, multipv: undefined};
    const calls = [
        {fen: FEN, depth: 11, multipv: 1, movetime: 400},
        {fen: FEN, depth: ANALYSIS.depth, multipv: ANALYSIS.multipv, movetime: ANALYSIS.movetime},
        {fen: FEN, depth: row.depth, multipv: Math.min(row.multipv, 30), movetime: row.movetime},
        {fen: FEN, depth: ANALYSIS.depth, multipv: 1, movetime: ANALYSIS.movetime},
        {fen: FEN, depth: ANALYSIS.depth, multipv: ANALYSIS.multipv, movetime: ANALYSIS.movetime},
    ];
    for (const call of calls) {
        await engine.analyse(call);
    }
    assert.equal(worker.sent.filter((command) => /undefined|NaN/.test(command)).length, 0, worker.sent.join(' | '));
    assert.equal(worker.sent.filter((command) => command === 'go').length, 1);
});

test('a worker that never answers bestmove rejects and releases the queue', async () => {
    const worker = stubWorker(silentRespond);
    const engine = createEngine({createWorker: () => worker, moveTimeoutMs: 50, stopTimeoutMs: 50});
    await assert.rejects(engine.analyse({fen: FEN, depth: 12, movetime: 500}), /timeout/);
    const second = engine.analyse({fen: FEN, depth: 4, movetime: 300});
    await assert.rejects(second, /timeout/);
    assert.equal(worker.sent.filter((command) => command.startsWith('position fen')).length, 2);
});

test('the shipped worker answers a go line that carries no depth', async () => {
    const worker = processWorker();
    const engine = createEngine({createWorker: () => worker, moveTimeoutMs: 10000});
    const result = await engine.analyse({fen: FEN, movetime: 300});
    engine.destroy();
    assert.match(result.best, /^[a-h][1-8][a-h][1-8][qrbn]?$/);
    assert.equal(worker.received.filter((line) => line.includes('CRITICAL ERROR')).length, 0);
});

test('the shipped worker dying mid-search rejects instead of locking the queue', async () => {
    const workers = [];
    const engine = createEngine({
        createWorker: () => {
            const worker = processWorker();
            const post = worker.postMessage;
            worker.postMessage = (command) => post(typeof command === 'string' && command.startsWith('go') ? 'go depth undefined' : command);
            workers.push(worker);
            return worker;
        },
        moveTimeoutMs: 2000,
        stopTimeoutMs: 500,
    });
    await assert.rejects(engine.analyse({fen: FEN, depth: 12, movetime: 500}), /timeout/);
    assert.ok(workers[0].received.some((line) => line.includes('CRITICAL ERROR')), workers[0].received.join(' | '));
    await assert.rejects(engine.analyse({fen: FEN, depth: 4, movetime: 300}), /timeout/);
    assert.equal(workers.length, 2);
    assert.deepEqual(
        workers.map((worker) => worker.sent.filter((command) => command.startsWith('position fen')).length),
        [1, 1],
    );
    engine.destroy();
});

test('a timed-out search is cancelled and its late bestmove never answers the next one', async () => {
    const worker = stubWorker(lateAnswerRespond());
    const engine = createEngine({createWorker: () => worker, moveTimeoutMs: 50, stopTimeoutMs: 500});
    await assert.rejects(engine.analyse({fen: FEN, depth: 12, movetime: 500}), /timeout/);
    assert.ok(worker.sent.includes('stop'), worker.sent.join(' | '));
    const second = await engine.analyse({fen: FEN, depth: 4, movetime: 300});
    assert.equal(second.best, 'e2e4');
    assert.equal(worker.terminated, 0);
});

test('a worker that will not answer its stop is replaced before the next search', async () => {
    const workers = [];
    const engine = createEngine({
        createWorker: () => {
            const worker = stubWorker(silentRespond);
            workers.push(worker);
            return worker;
        },
        moveTimeoutMs: 50,
        stopTimeoutMs: 50,
    });
    await assert.rejects(engine.analyse({fen: FEN, depth: 4}), /timeout/);
    assert.ok(workers[0].sent.includes('stop'), workers[0].sent.join(' | '));
    assert.equal(workers[0].terminated, 1);
    await assert.rejects(engine.analyse({fen: FEN, depth: 4}), /timeout/);
    assert.equal(workers.length, 2);
});

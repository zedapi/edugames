import {lastCompletedLines} from './bot-policy.js';

export const ENGINE_URL = '/assets/chess/engine/19.0.1/stockfish-19-lite-single.js';

const INFO_PATTERN = /^info .*\bdepth (\d+)\b/;

export function parseInfo(text) {
    if (!INFO_PATTERN.test(text) || !/\bpv\b/.test(text)) {
        return null;
    }
    const depth = Number(text.match(/\bdepth (\d+)/)[1]);
    const multipvMatch = text.match(/\bmultipv (\d+)/);
    const cpMatch = text.match(/\bscore cp (-?\d+)/);
    const mateMatch = text.match(/\bscore mate (-?\d+)/);
    if (!cpMatch && !mateMatch) {
        return null;
    }
    const pv = text.slice(text.indexOf(' pv ') + 4).trim().split(/\s+/);
    return {
        depth,
        multipv: multipvMatch ? Number(multipvMatch[1]) : 1,
        cp: cpMatch ? Number(cpMatch[1]) : null,
        mate: mateMatch ? Number(mateMatch[1]) : null,
        pv,
    };
}

export function parseBestMove(text) {
    const match = text.match(/^bestmove (\S+)/);
    if (!match) {
        return null;
    }
    return match[1] === '(none)' ? null : match[1];
}

export function positionCommand(fen, moves) {
    const base = fen ? `position fen ${fen}` : 'position startpos';
    return moves && moves.length > 0 ? `${base} moves ${moves.join(' ')}` : base;
}

export function createEngine(options = {}) {
    const {
        workerUrl = ENGINE_URL,
        createWorker = (url) => new Worker(url),
        onProgress = () => {},
        loadTimeoutMs = 30000,
        moveTimeoutMs = 15000,
        stopTimeoutMs = 2000,
    } = options;

    let worker = null;
    let ready = null;
    let busy = Promise.resolve();
    let listener = null;
    let destroyed = false;

    function send(command) {
        worker.postMessage(command);
    }

    function handleMessage(event) {
        const text = typeof event === 'string' ? event : event.data;
        if (typeof text === 'string' && listener) {
            listener(text);
        }
    }

    function waitFor(matcher, timeoutMs) {
        return new Promise((resolve, reject) => {
            let timer = null;
            const previous = listener;
            const finish = (value, error) => {
                globalThis.clearTimeout(timer);
                listener = previous;
                if (error) {
                    reject(error);
                } else {
                    resolve(value);
                }
            };
            if (timeoutMs) {
                timer = globalThis.setTimeout(() => finish(null, new Error('timeout')), timeoutMs);
            }
            listener = (text) => {
                const value = matcher(text);
                if (value !== undefined) {
                    finish(value);
                }
            };
        });
    }

    function start() {
        if (destroyed) {
            return Promise.reject(new Error('destroyed'));
        }
        if (ready) {
            return ready;
        }
        onProgress({state: 'loading', percent: 0});
        ready = (async () => {
            worker = createWorker(workerUrl);
            worker.onmessage = handleMessage;
            worker.onerror = () => {
                if (listener) {
                    listener('error');
                }
            };
            try {
                const channel = typeof MessageChannel === 'function' ? new MessageChannel() : null;
                if (channel) {
                    channel.port1.onmessage = (message) => {
                        if (message.data && typeof message.data.percent === 'number') {
                            onProgress({state: 'loading', percent: message.data.percent});
                        }
                    };
                    worker.postMessage({progressPort: channel.port2}, [channel.port2]);
                }
            } catch (error) {
                onProgress({state: 'loading', percent: 0});
            }
            const uciok = waitFor((text) => (text === 'uciok' ? true : text === 'error' ? Promise.reject(new Error('worker')) : undefined), loadTimeoutMs);
            send('uci');
            await uciok;
            const isready = waitFor((text) => (text === 'readyok' ? true : undefined), loadTimeoutMs);
            send('isready');
            await isready;
            onProgress({state: 'ready', percent: 1});
            return true;
        })().catch((error) => {
            onProgress({state: 'error', percent: 0});
            if (worker) {
                worker.terminate();
                worker = null;
            }
            ready = null;
            throw error;
        });
        return ready;
    }

    function analyse({fen = null, moves = [], depth = null, multipv = null, movetime = null, newGame = false}) {
        const run = async () => {
            await start();
            if (newGame) {
                send('ucinewgame');
                send('isready');
                await waitFor((text) => (text === 'readyok' ? true : undefined));
            }
            if (Number.isFinite(multipv)) {
                send(`setoption name MultiPV value ${multipv}`);
            }
            send(positionCommand(fen, moves));
            const collected = [];
            const finished = waitFor((text) => {
                const info = parseInfo(text);
                if (info) {
                    collected.push(info);
                    return undefined;
                }
                if (text.startsWith('bestmove')) {
                    return parseBestMove(text) ?? false;
                }
                return undefined;
            }, moveTimeoutMs);
            const limits = [];
            if (Number.isFinite(depth)) {
                limits.push(`depth ${depth}`);
            }
            if (Number.isFinite(movetime)) {
                limits.push(`movetime ${movetime}`);
            }
            send(['go', ...limits].join(' '));
            let best = null;
            try {
                best = await finished;
            } catch (error) {
                await abandonSearch();
                throw error;
            }
            const lines = lastCompletedLines(collected, multipv);
            return {lines, best: best === false ? null : best};
        };
        const result = busy.then(run, run);
        busy = result.catch(() => {});
        return result;
    }

    function stop() {
        if (worker) {
            send('stop');
        }
    }

    function discardWorker() {
        if (worker) {
            worker.terminate();
            worker = null;
        }
        ready = null;
    }

    // A search the wait gave up on keeps running, and its bestmove would answer the
    // next `go` for a position it never saw. Cancelling it and consuming that one
    // answer leaves the worker clean; a worker that will not answer is dropped,
    // because no later wait can tell its bestmove from its own.
    async function abandonSearch() {
        if (!worker) {
            return;
        }
        stop();
        try {
            await waitFor((text) => (text.startsWith('bestmove') ? true : undefined), stopTimeoutMs);
        } catch (error) {
            discardWorker();
        }
    }

    function destroy() {
        destroyed = true;
        if (worker) {
            try {
                send('quit');
            } catch (error) {
                worker = null;
            }
            if (worker) {
                worker.terminate();
            }
            worker = null;
        }
        ready = null;
    }

    return {start, analyse, stop, destroy};
}

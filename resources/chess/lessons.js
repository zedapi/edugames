import {Chess} from 'chess.js';
import data from './lessons.json' with {type: 'json'};

export const LESSONS = data.lessons;
export const GROUPS = ['pieces', 'rules', 'first-mates'];

export function findLesson(slug) {
    return LESSONS.find((lesson) => lesson.slug === slug) || null;
}

function loadStars(fen) {
    const chess = new Chess(fen, {skipValidation: true});
    chess.setTurn('w');
    return chess;
}

function uciOf(move) {
    return move.from + move.to + (move.promotion || '');
}

export function startTask(task) {
    return {
        kind: task.kind,
        fen: task.fen,
        index: 0,
        remaining: task.kind === 'stars' ? [...task.stars] : [],
    };
}

export function boardFor(task, state) {
    return task.kind === 'stars' ? loadStars(state.fen) : new Chess(state.fen);
}

export function targets(task, state, square) {
    const chess = boardFor(task, state);
    const seen = new Map();
    chess.moves({square, verbose: true}).forEach((move) => {
        const entry = seen.get(move.to) || {to: move.to, capture: false, promotion: false};
        entry.capture = entry.capture || Boolean(move.captured);
        entry.promotion = entry.promotion || Boolean(move.promotion);
        seen.set(move.to, entry);
    });
    return [...seen.values()];
}

function accepted(step) {
    return Array.isArray(step) ? step : [step];
}

export function tryMove(task, state, move) {
    const chess = boardFor(task, state);
    let played;
    try {
        played = chess.move({from: move.from, to: move.to, promotion: move.promotion || undefined});
    } catch (error) {
        return {outcome: 'illegal', state};
    }
    const uci = uciOf(played);

    if (task.kind === 'stars') {
        chess.setTurn('w');
        const remaining = state.remaining.filter((square) => square !== played.to);
        const next = {...state, fen: chess.fen(), remaining};
        return {outcome: remaining.length === 0 ? 'done' : 'progress', state: next, played: [{uci, san: played.san, by: 'you'}], capture: Boolean(played.captured)};
    }

    if (task.kind === 'mate1') {
        if (chess.isCheckmate()) {
            return {outcome: 'done', state: {...state, fen: chess.fen(), index: 1}, played: [{uci, san: played.san, by: 'you'}]};
        }
        return {outcome: 'wrong', state, flag: chess.isStalemate() ? 'stalemate' : chess.isCheck() ? 'check' : null};
    }

    const step = accepted(task.solution[state.index]);
    if (!step.includes('*') && !step.includes(uci)) {
        return {outcome: 'wrong', state, flag: chess.isStalemate() ? 'stalemate' : null};
    }
    const log = [{uci, san: played.san, by: 'you'}];
    let index = state.index + 1;
    while (index < task.solution.length && !chess.isGameOver()) {
        const reply = accepted(task.solution[index])[0];
        const made = chess.move({from: reply.slice(0, 2), to: reply.slice(2, 4), promotion: reply.slice(4, 5) || undefined});
        log.push({uci: reply, san: made.san, by: 'reply'});
        index += 1;
        if (index < task.solution.length) {
            break;
        }
    }
    const next = {...state, fen: chess.fen(), index};
    return {outcome: index >= task.solution.length ? 'done' : 'progress', state: next, played: log};
}

export function solveStars(task) {
    const start = loadStars(task.fen);
    const piece = start.board().flat().find((cell) => cell);
    if (!piece) {
        return null;
    }
    const goal = new Set(task.stars);
    const initial = {fen: task.fen, collected: new Set()};
    const key = (fen, collected) => `${fen.split(' ')[0]}|${[...collected].sort().join(',')}`;
    let frontier = [initial];
    const seen = new Set([key(initial.fen, initial.collected)]);
    for (let depth = 1; depth <= task.limit; depth += 1) {
        const next = [];
        for (const entry of frontier) {
            const chess = loadStars(entry.fen);
            for (const move of chess.moves({verbose: true})) {
                const collected = new Set(entry.collected);
                if (goal.has(move.to)) {
                    collected.add(move.to);
                }
                if (collected.size === goal.size) {
                    return depth;
                }
                const after = loadStars(move.after);
                const id = key(after.fen(), collected);
                if (!seen.has(id)) {
                    seen.add(id);
                    next.push({fen: after.fen(), collected});
                }
            }
        }
        frontier = next;
    }
    return null;
}

import {Chess} from 'chess.js';

export const CODES = ['mate', 'promote', 'wins_piece', 'saves_piece', 'check', 'castle', 'develop', 'centre', 'best'];
export const REFUSALS = ['not_turn', 'in_check', 'pinned', 'king_unsafe', 'not_move'];

const VALUES = {p: 1, n: 3, b: 3, r: 5, q: 9, k: 100};
const HOME_SQUARES = {w: ['b1', 'g1', 'c1', 'f1'], b: ['b8', 'g8', 'c8', 'f8']};
const CENTRE_SQUARES = ['d4', 'e4', 'd5', 'e5'];

function opponent(color) {
    return color === 'w' ? 'b' : 'w';
}

function isThreatened(chess, square, color) {
    const piece = chess.get(square);
    if (!piece) {
        return false;
    }
    const attackers = chess.attackers(square, opponent(color));
    if (attackers.length === 0) {
        return false;
    }
    const cheaper = attackers.some((from) => VALUES[chess.get(from).type] < VALUES[piece.type]);
    const defended = chess.attackers(square, color).length > 0;
    return cheaper || !defended;
}

function winsPiece(before, move, after) {
    if (!move.captured) {
        return false;
    }
    const canRecapture = after.moves({verbose: true}).some((reply) => reply.to === move.to && reply.captured);
    return !canRecapture || VALUES[move.captured] > VALUES[move.piece];
}

function savesPiece(before, move, after) {
    if (move.piece === 'k' || move.piece === 'p') {
        return false;
    }
    if (!isThreatened(before, move.from, move.color)) {
        return false;
    }
    return !isThreatened(after, move.to, move.color);
}

function fullmove(fen) {
    return Number(fen.split(' ')[5]);
}

export function explainMove(fen, uci, options = {}) {
    const before = new Chess(fen);
    const move = before.move({from: uci.slice(0, 2), to: uci.slice(2, 4), promotion: uci.slice(4, 5) || undefined});
    const after = new Chess(move.after);
    const number = fullmove(fen);

    if (after.isCheckmate()) {
        return 'mate';
    }
    if (move.promotion) {
        return 'promote';
    }
    if (winsPiece(before, move, after)) {
        return 'wins_piece';
    }
    if (savesPiece(new Chess(fen), move, after)) {
        return 'saves_piece';
    }
    if (after.isCheck()) {
        return 'check';
    }
    if (move.isKingsideCastle() || move.isQueensideCastle()) {
        return 'castle';
    }
    if ((move.piece === 'n' || move.piece === 'b') && HOME_SQUARES[move.color].includes(move.from) && number < 12) {
        return 'develop';
    }
    if (move.piece === 'p' && CENTRE_SQUARES.includes(move.to) && number < 10) {
        return 'centre';
    }
    if (options.engineBest) {
        return 'best';
    }
    return null;
}

export function explainRefusal(fen, from, to) {
    const chess = new Chess(fen);
    const piece = chess.get(from);
    if (!piece || piece.color !== chess.turn()) {
        return 'not_turn';
    }
    if (chess.isCheck()) {
        return 'in_check';
    }
    if (piece.type === 'k') {
        return to && chess.attackers(to, opponent(piece.color)).length > 0 ? 'king_unsafe' : 'not_move';
    }
    const probe = new Chess(fen);
    probe.remove(from);
    const king = probe.findPiece({type: 'k', color: piece.color})[0];
    const exposed = Boolean(king) && probe.isAttacked(king, opponent(piece.color));
    if (!exposed) {
        return 'not_move';
    }
    if (!to) {
        return chess.moves({square: from}).length === 0 ? 'pinned' : 'not_move';
    }
    return reachesGeometrically(piece.type, from, to) ? 'pinned' : 'not_move';
}

function reachesGeometrically(type, from, to) {
    const dx = Math.abs(from.charCodeAt(0) - to.charCodeAt(0));
    const dy = Math.abs(Number(from[1]) - Number(to[1]));
    if (type === 'r') {
        return (dx === 0) !== (dy === 0);
    }
    if (type === 'b') {
        return dx === dy && dx > 0;
    }
    if (type === 'q') {
        return dx === dy ? dx > 0 : (dx === 0) !== (dy === 0);
    }
    if (type === 'n') {
        return (dx === 1 && dy === 2) || (dx === 2 && dy === 1);
    }
    return false;
}

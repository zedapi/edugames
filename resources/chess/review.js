import {Chess} from 'chess.js';
import {ANALYSIS, lineScore} from './bot-policy.js';
import {explainMove} from './coach.js';
import {closeDialog, h, icon, openDialog} from './dom.js';

const MIN_LOSS = 100;

const measured = new Map();

function toMove(uci) {
    return {from: uci.slice(0, 2), to: uci.slice(2, 4), promotion: uci.slice(4, 5) || undefined};
}

async function measure(engine, fenBefore, uci) {
    const key = `${fenBefore} ${uci}`;
    if (measured.has(key)) {
        return measured.get(key);
    }
    const before = await engine.analyse({fen: fenBefore, depth: ANALYSIS.depth, multipv: ANALYSIS.multipv, movetime: ANALYSIS.movetime});
    if (before.lines.length === 0) {
        return null;
    }
    const best = lineScore(before.lines[0]);
    const bestUci = before.lines[0].pv[0];
    let loss = 0;
    if (bestUci !== uci) {
        const listed = before.lines.find((line) => line.pv[0] === uci);
        if (listed) {
            loss = best - lineScore(listed);
        } else {
            const afterBoard = new Chess(fenBefore);
            afterBoard.move(toMove(uci));
            if (!afterBoard.isCheckmate()) {
                const after = await engine.analyse({fen: afterBoard.fen(), depth: ANALYSIS.depth, multipv: 1, movetime: ANALYSIS.movetime});
                loss = after.lines.length > 0 ? best + lineScore(after.lines[0]) : 0;
            }
        }
    }
    const outcome = {loss, bestUci};
    measured.set(key, outcome);
    return outcome;
}

export async function reviewGame({engine, moves, color, onProgress = () => {}, limit = 3, isCancelled = () => false}) {
    const mine = color === 'black' ? 'b' : 'w';
    const chess = new Chess();
    const own = [];
    moves.forEach((uci, index) => {
        if (chess.turn() === mine) {
            own.push({index, fenBefore: chess.fen(), uci});
        }
        chess.move(toMove(uci));
    });

    const items = [];
    for (let position = 0; position < own.length; position += 1) {
        if (isCancelled()) {
            return null;
        }
        const entry = own[position];
        const outcome = await measure(engine, entry.fenBefore, entry.uci);
        if (outcome && outcome.loss >= MIN_LOSS) {
            const probe = new Chess(entry.fenBefore);
            const played = probe.move(toMove(entry.uci)).san;
            const bestSan = new Chess(entry.fenBefore).move(toMove(outcome.bestUci)).san;
            items.push({
                ply: entry.index + 1,
                moveNumber: Math.floor(entry.index / 2) + 1,
                played: entry.uci,
                playedSan: played,
                best: outcome.bestUci,
                bestSan,
                fenBefore: entry.fenBefore,
                loss: outcome.loss,
                code: explainMove(entry.fenBefore, outcome.bestUci, {engineBest: true}) || 'best',
            });
        }
        onProgress((position + 1) / own.length);
    }
    return items.sort((a, b) => b.loss - a.loss).slice(0, limit).sort((a, b) => a.ply - b.ply);
}

export function showReviewItem({board, item, t}) {
    board.clearArrows();
    board.setPosition(item.fenBefore, false);
    board.markLast(null, null);
    board.markCheck(null);
    board.arrow(item.played.slice(0, 2), item.played.slice(2, 4), 'bad');
    board.arrow(item.best.slice(0, 2), item.best.slice(2, 4), 'best');
    board.announce(t('review.item', {n: item.moveNumber, played: item.playedSan, best: item.bestSan}));
}

export function openReview({moves, color, t, board, host = document.body, createEngine}) {
    const progress = h('progress', {class: 'chess-progress', max: '100', value: '0', 'aria-label': t('review.analysing')});
    const status = h('p', {class: 'chess-dialog__text', role: 'status'}, t('review.analysing'));
    const list = h('div', {class: 'chess-review'});
    const closeButton = h('button', {type: 'button', class: 'chess-btn'}, icon('x'), t('review.close'));
    const dialog = h(
        'dialog',
        {class: 'chess-dialog', 'aria-labelledby': 'chess-review-title'},
        h('h2', {class: 'chess-dialog__title', id: 'chess-review-title'}, t('review.title')),
        status,
        progress,
        list,
        h('div', {class: 'chess-dialog__buttons'}, closeButton),
    );
    let cancelled = false;
    const close = () => closeDialog(dialog);
    closeButton.addEventListener('click', close);
    dialog.addEventListener('close', () => {
        cancelled = true;
        dialog.remove();
    });
    host.append(dialog);
    openDialog(dialog);
    closeButton.focus();

    const engine = createEngine();
    engine.start()
        .then(() => reviewGame({
            engine,
            moves,
            color,
            isCancelled: () => cancelled,
            onProgress: (share) => {
                progress.value = Math.round(share * 100);
            },
        }))
        .then((items) => {
            if (items === null) {
                return;
            }
            progress.remove();
            if (items.length === 0) {
                status.textContent = t('review.none');
                return;
            }
            status.textContent = t('review.summary', {count: items.length});
            items.forEach((item) => {
                const show = h('button', {type: 'button', class: 'chess-btn chess-btn--soft'}, icon('eye'), t('review.show'));
                show.addEventListener('click', () => {
                    close();
                    showReviewItem({board, item, t});
                });
                list.append(h(
                    'div',
                    {class: 'chess-review__item'},
                    h('p', {class: 'chess-review__title'}, t('review.item', {n: item.moveNumber, played: item.playedSan, best: item.bestSan})),
                    h('p', {class: 'chess-review__text'}, t(`coach.${item.code}.text`, {move: item.bestSan})),
                    show,
                ));
            });
        })
        .catch(() => {
            progress.remove();
            status.textContent = t('review.error');
        });
}

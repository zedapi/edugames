import {h} from './dom.js';

const PIECE_VALUE = {p: 1, n: 3, b: 3, r: 5, q: 9, k: 0};
const MIN_SHARE = 0.03;
const MAX_SHARE = 0.97;

export function evalShare({cp = null, mate = null}) {
    if (mate !== null && mate !== undefined) {
        return mate > 0 ? 1 : 0;
    }
    if (cp === null || cp === undefined || Number.isNaN(Number(cp))) {
        return 0.5;
    }
    const share = 1 / (1 + Math.exp(-Number(cp) / 320));
    return Math.min(MAX_SHARE, Math.max(MIN_SHARE, share));
}

export function formatEval({cp = null, mate = null}, digits = 1) {
    if (mate !== null && mate !== undefined) {
        return `M${Math.abs(Number(mate))}`;
    }
    if (cp === null || cp === undefined || Number.isNaN(Number(cp))) {
        return '';
    }
    const pawns = Number(Math.abs(Number(cp) / 100).toFixed(digits));
    return pawns >= 10 ? String(Math.round(pawns)) : pawns.toFixed(digits);
}

export function leadOf({cp = null, mate = null}, digits = 1) {
    if (mate !== null && mate !== undefined) {
        return Number(mate) > 0 ? 'white' : 'black';
    }
    if (cp === null || cp === undefined || Number.isNaN(Number(cp))) {
        return 'even';
    }
    const pawns = Number((Number(cp) / 100).toFixed(digits));
    return pawns > 0 ? 'white' : pawns < 0 ? 'black' : 'even';
}

export function materialBalance(fen) {
    return String(fen).split(' ')[0].split('').reduce((total, char) => {
        const value = PIECE_VALUE[char.toLowerCase()];
        if (value === undefined) {
            return total;
        }
        return total + (char === char.toUpperCase() ? value : -value);
    }, 0);
}

export function whiteScore({cp = null, mate = null}, turn) {
    const sign = turn === 'b' ? -1 : 1;
    return {
        cp: cp === null || cp === undefined ? null : sign * Number(cp),
        mate: mate === null || mate === undefined ? null : sign * Number(mate),
    };
}

export function createEvalBar({t, digits = 1, labelKey = 'eval.label', scorePrefix = 'eval.'}) {
    const fill = h('span', {class: 'chess-eval__fill'});
    const value = h('span', {class: 'chess-eval__value'});
    const track = h('span', {class: 'chess-eval__track'}, fill, h('span', {class: 'chess-eval__mid'}), value);
    const node = h('div', {class: 'chess-eval', role: 'img', title: t(labelKey), 'aria-label': t(labelKey), 'data-pending': ''}, track);
    let flipped = false;
    let waiting = true;
    let current = {cp: 0, mate: null};

    function paint() {
        const share = evalShare(current);
        const lead = waiting ? 'even' : leadOf(current, digits);
        fill.style.height = `${Math.round(share * 1000) / 10}%`;
        value.textContent = waiting ? '' : formatEval(current, digits);
        node.dataset.ahead = lead;
        node.dataset.flip = flipped ? '1' : '0';
        value.dataset.on = flipped ? (share > 0.82 ? 'white' : 'black') : (share < 0.18 ? 'black' : 'white');
        if (waiting) {
            node.setAttribute('aria-label', t(labelKey));
            return;
        }
        node.setAttribute('aria-label', lead === 'even' ? t(`${scorePrefix}even`) : t(`${scorePrefix}${lead}`, {value: formatEval(current, digits)}));
    }

    function settle(score) {
        current = score;
        waiting = false;
        node.removeAttribute('data-pending');
        paint();
    }

    paint();

    return {
        node,
        setOrientation(color) {
            flipped = color === 'black';
            paint();
        },
        set(score, turn = 'w') {
            settle(whiteScore(score, turn));
        },
        setMaterial(fen) {
            settle({cp: materialBalance(fen) * 100, mate: null});
        },
        pending() {
            node.setAttribute('data-pending', '');
        },
    };
}

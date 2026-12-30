import { findMathSpans } from '../lib/quiz-mathjax.js';

const WIDTHS = new Map();
const CUT = '…\u2060';
let pen = null;

export const measured = (weight) => (text) => {
    const key = `${weight}${text}`;

    if (! WIDTHS.has(key)) {
        pen ??= document.createElement('canvas').getContext('2d');
        pen.font = `${weight} 100px Onest, "Segoe UI", sans-serif`;
        WIDTHS.set(key, pen.measureText(text).width / 100);
    }

    return WIDTHS.get(key);
};

export const forgetWidths = () => WIDTHS.clear();

export const hasFormula = (text) => findMathSpans(text).length > 0;

export function countLines(text, room, measure) {
    let lines = 0;
    let broken = false;

    for (const part of text.split('\n')) {
        let used = 0;

        lines += 1;

        for (const word of part.split(/\s+/).filter(Boolean)) {
            const wide = measure(word);
            const next = used === 0 ? wide : used + measure(' ') + wide;

            if (next <= room) {
                used = next;
            } else {
                if (used > 0) lines += 1;

                used = wide;

                if (wide > room) {
                    broken = true;
                    used = 0;

                    for (const letter of word) {
                        const step = measure(letter);

                        if (used > 0 && used + step > room) {
                            lines += 1;
                            used = 0;
                        }

                        used += step;
                    }
                }
            }
        }
    }

    return { lines, broken };
}

export function fitText({ text, width, height, min, max, line = 1.2, most = Infinity, measure }) {
    for (let size = Math.round(max); size >= min; size -= 1) {
        const { lines, broken } = countLines(text, (width - 1) / size, measure);

        if (! broken && lines <= most && lines * size * line <= height + 0.5) return { size, lines, fits: true };
    }

    const { lines } = countLines(text, (width - 1) / min, measure);

    return { size: min, lines, fits: lines <= most && lines * min * line <= height + 0.5 };
}

export function cutText({ text, width, size, most, measure, end = false }) {
    const letters = [...text];
    let low = 0;
    let high = letters.length;

    while (low < high) {
        const middle = Math.ceil((low + high) / 2);
        const piece = end ? `${CUT}${letters.slice(-middle).join('').trimStart()}` : `${letters.slice(0, middle).join('').trimEnd()}…`;

        if (countLines(piece, (width - 1) / size, measure).lines <= most) low = middle;
        else high = middle - 1;
    }

    return end ? `${CUT}${letters.slice(letters.length - low).join('').trimStart()}` : `${letters.slice(0, low).join('').trimEnd()}…`;
}

export function fitNames({ names, boxes, measure }) {
    const fitted = names.map((name, index) => {
        const { width, most, max } = boxes[index];
        const large = fitText({ text: name, width, height: Infinity, min: 16, max, most: Math.min(2, most), measure });

        const best = large.fits ? large : fitText({ text: name, width, height: Infinity, min: 16, max: Math.min(max, 20), most, measure });

        return { text: name, ...best, split: best.fits && countLines(name, (width - 1) / best.size, measure).broken };
    });
    const cut = fitted.map((name, index) => (name.fits || hasFormula(name.text)
        ? null
        : cutText({ text: name.text, width: boxes[index].width, size: 16, most: boxes[index].most, measure })));

    return fitted.map((name, index) => {
        if (cut[index] === null) return name;

        const twin = cut.some((other, at) => at !== index && other !== null && (other === cut[index] || names[at].startsWith(cut[index].slice(0, -1))));

        return {
            ...name,
            lines: boxes[index].most,
            text: twin ? cutText({ text: name.text, width: boxes[index].width, size: 16, most: boxes[index].most, measure, end: true }) : cut[index],
        };
    });
}

const SUM = /\d+(?:,\d+)?(?: [+−·:×÷=<>≈] (?:\d+(?:,\d+)?|\?))+/g;
const SHORT = 12;
const FRACTION = /(^|[^\d/,])(\d{1,3})\/(\d{1,3})(?![\d/])/g;
const DIGIT = 0.64;
const SMALLER = 0.85;
const AIR = 0.12;
const BAR = 0.075;
const APART = 0.51;

const num = (value) => Number(value.toFixed(2));
const escape = (value) => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

export function runsOf(text) {
    const runs = [];
    let from = 0;

    [...text.matchAll(FRACTION)].forEach(({ 0: whole, 1: before, 2: top, 3: low, index }) => {
        runs.push(text.slice(from, index + before.length), { top, low });
        from = index + whole.length;
    });
    runs.push(text.slice(from));

    return runs.filter((run) => run !== '');
}

export const hasFraction = (text) => runsOf(text).some((run) => typeof run !== 'string');

export const lettersIn = (text) => runsOf(text).reduce((count, run) => count + (typeof run === 'string' ? run.length : Math.max(run.top.length, run.low.length)), 0);

export const fractionWidth = ({ top, low }, size) => (Math.max(top.length, low.length) * DIGIT + AIR * 2) * SMALLER * size;

export const fractionHeight = (size) => (APART * 2 + 0.72) * SMALLER * size;

export function fractionMarkup({ top, low }, { x, y, size, colour, weight, halo = '' }) {
    const digits = size * SMALLER;
    const wide = fractionWidth({ top, low }, size);
    const number = (value, middle) => `<text x="${num(x)}" y="${num(middle + digits * 0.355)}" font-size="${num(digits)}" font-weight="${weight}" text-anchor="middle" fill="${colour}"${halo}>${value}</text>`;

    return number(top, y - digits * APART)
        + number(low, y + digits * APART)
        + `<rect x="${num(x - wide / 2)}" y="${num(y - (digits * BAR) / 2)}" width="${num(wide)}" height="${num(digits * BAR)}" fill="${colour}"${halo}/>`;
}

export const written = (text) => runsOf(text).map((run) => (typeof run === 'string'
    ? escape(run)
    : `<span class="ls-frac"><span>${run.top}/${run.low}</span><span aria-hidden="true" data-top="${run.top}" data-low="${run.low}"></span></span>`)).join('');

export const tied = (text) => text.replace(SUM, (found) => (found.length > SHORT ? found : found.replaceAll(' ', '\u00A0')));

export function writeIn(node, text) {
    if (hasFraction(text)) {
        node.innerHTML = written(tied(text));
    } else {
        node.textContent = tied(text);
    }
}

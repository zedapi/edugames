import { fractionWidth, runsOf } from './fraction.js';
import { shown } from './notation.js';

export const WIDE = 1200;
export const NARROW = 600;
export const MOST_ACTIONS = 40;

const CHOICES = 3;

const GROUPED_FROM = 10000;

export const numeral = (value) => (Math.abs(value) < GROUPED_FROM ? String(value) : String(value).replace(/\B(?=(\d{3})+$)/g, '\u202f'));

const plainLength = (text, size) => [...text].reduce((sum, char) => sum + (/\s/.test(char) ? 0.27 : /[.,:'·]/.test(char) ? 0.3 : 0.64), 0) * size;

export const lengthOf = (text, size) => runsOf(String(text)).reduce((sum, run) => sum + (typeof run === 'string' ? plainLength(run, size) : fractionWidth(run, size)), 0);

export const range = (count, from = 0) => Array.from({ length: Math.max(0, count) }, (_, index) => from + index);

export const sum = (values) => values.reduce((total, value) => total + value, 0);

export function phrase(words, key, values = {}) {
    const text = key.split('.').reduce((found, name) => found?.[name], words);

    if (typeof text !== 'string') {
        throw new Error(`${key}: there are no such words`);
    }

    return text.replace(/:(\w+)/g, (found, name) => (`@${name}` in values ? phrase(words, values[`@${name}`]) : name in values ? shown(String(values[name]), words) : found));
}

export function mixed(list, seed) {
    const left = [...list];
    const out = [];
    let value = [...String(seed)].reduce((total, char) => (total * 31 + char.codePointAt(0)) % 99991, 7);

    while (left.length > 0) {
        value = (value * 211 + 73) % 99991;
        out.push(...left.splice(value % left.length, 1));
    }

    return out;
}

export function choicesOf(right, wrong, seed, { step = 1, allowed = (value) => value >= 0 } = {}) {
    const near = range(CHOICES * 3, 1).flatMap((times) => [right + times * step, right - times * step]);
    const others = [...new Set([...wrong, ...near])].filter((value) => value !== right && allowed(value));

    return mixed([right, ...others.slice(0, CHOICES - 1)], seed);
}

export function calculationsOf([text, answer], wrong, seed) {
    return mixed([text, ...new Set(wrong.filter(([, value]) => value !== answer).map(([other]) => other))], seed);
}

export const accept = (state) => ({ state, result: 'right', reason: null });
export const refuse = (state, key, values = {}) => ({ state, result: 'wrong', reason: [key, values] });
export const ignore = (state) => ({ state, result: 'free', reason: null });

export function walkThrough(tool, scene, from = tool.start(scene)) {
    const states = [from];

    while (states.length <= MOST_ACTIONS && !tool.done(scene, states.at(-1))) {
        const action = tool.next(scene, states.at(-1));
        const outcome = action === null ? null : tool.act(scene, states.at(-1), action);

        if (outcome?.result !== 'right') {
            throw new Error(`${scene.type}: its own next action is refused`);
        }

        states.push(outcome.state);
    }

    if (!tool.done(scene, states.at(-1))) {
        throw new Error(`${scene.type}: does not end in ${MOST_ACTIONS} actions`);
    }

    return states;
}

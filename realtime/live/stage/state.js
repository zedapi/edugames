export const LOCALES = Object.freeze(['en', 'uz', 'ru', 'de', 'es']);
export const SCENES = Object.freeze(['idle', 'match', 'result', 'break', 'end']);
export const OPERATIONS = Object.freeze(['+', '-', '*', '/', 'compare']);
export const ANIMALS = Object.freeze([
    'fox', 'owl', 'bear', 'wolf', 'hare', 'lynx', 'deer', 'hawk', 'crane', 'otter', 'panda', 'tiger',
    'lion', 'eagle', 'falcon', 'dolphin', 'turtle', 'penguin', 'koala', 'camel', 'horse', 'swan', 'beaver', 'squirrel',
]);

const REORDER_WINDOW_MS = 2000;
const QUESTION_TEXT = /^[0-9+\-*/x×÷−:=?<> ]{1,24}$/;
const OPTION_TEXT = /^(?:-?[0-9]{1,6}|[<=>])$/;

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const isInteger = (value, min, max) => Number.isSafeInteger(value) && value >= min && value <= max;
const isAmount = (value) => typeof value === 'number' && Number.isFinite(value) && value >= 0;

function validQuestion(question) {
    if (question === null) {
        return true;
    }
    return isObject(question)
        && isInteger(question.seq, 0, Number.MAX_SAFE_INTEGER)
        && typeof question.text === 'string' && QUESTION_TEXT.test(question.text)
        && Array.isArray(question.options) && (question.options.length === 3 || question.options.length === 4)
        && question.options.every((option) => typeof option === 'string' && OPTION_TEXT.test(option))
        && typeof question.answered === 'boolean'
        && (question.answered ? typeof question.isCorrect === 'boolean' : question.isCorrect === null)
        && (question.picked === undefined
            || (question.answered && isInteger(question.picked, 0, question.options.length - 1)));
}

function validSide(side) {
    return isObject(side)
        && isObject(side.alias)
        && ANIMALS.includes(side.alias.key)
        && isInteger(side.alias.n, 10, 99)
        && typeof side.bot === 'boolean'
        && isInteger(side.score, 0, 9999)
        && validQuestion(side.question);
}

function validMatch(match, scene) {
    return isObject(match)
        && typeof match.id === 'string' && match.id !== ''
        && Array.isArray(match.operations) && match.operations.length > 0
        && match.operations.every((operation) => OPERATIONS.includes(operation))
        && new Set(match.operations).size === match.operations.length
        && isInteger(match.difficulty, 1, 3)
        && isAmount(match.limitSec) && match.limitSec > 0
        && isAmount(match.remainingMs)
        && isObject(match.rope)
        && isAmount(match.rope.limit) && match.rope.limit > 0
        && Number.isFinite(match.rope.position) && Math.abs(match.rope.position) <= match.rope.limit
        && isObject(match.sides)
        && validSide(match.sides.left)
        && validSide(match.sides.right)
        && (scene === 'result' ? ['left', 'right', 'draw'].includes(match.winner) : match.winner === null);
}

export function isValidState(state) {
    if (!isObject(state)
        || state.v !== 1
        || !isInteger(state.generation, 0, 0xffff)
        || !isInteger(state.tick, 0, 0xffffffff)
        || !isInteger(state.revision, 0, Number.MAX_SAFE_INTEGER)
        || !SCENES.includes(state.scene)
        || !LOCALES.includes(state.locale)) {
        return false;
    }
    const counts = state.scene === 'result' || state.scene === 'break';
    if (counts ? !isAmount(state.nextInMs) : state.nextInMs !== null) {
        return false;
    }
    return state.scene === 'match' || state.scene === 'result'
        ? validMatch(state.match, state.scene)
        : state.match === null;
}

export function isStale(candidate, painted) {
    if (!painted) {
        return false;
    }
    if (candidate.order < painted.order) {
        return true;
    }
    const age = (painted.state.tick - candidate.state.tick) | 0;
    return candidate.state.generation === painted.state.generation && age > 0 && age < REORDER_WINDOW_MS;
}

export function formatClock(milliseconds) {
    const seconds = Math.ceil(milliseconds / 1000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

export function formatQuestion(text) {
    return text.replace(/[x*]/g, '×').replace(/-/g, '−').replace(/\//g, '÷');
}

export function translate(template, values) {
    return template.replace(/:([a-z]+)/g, (token, name) => (name in values ? String(values[name]) : token));
}

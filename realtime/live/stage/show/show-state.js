import { LOCALES } from '../state.js';

export { formatClock, isStale, LOCALES, translate } from '../state.js';

export const SCENES = Object.freeze(['opening', 'pair', 'question', 'answer', 'result', 'table', 'closing']);
export const CHARACTERS = Object.freeze(['sage', 'counter', 'steady', 'watcher', 'stubborn', 'lucky', 'swift', 'hasty']);
export const STAGES = Object.freeze(['a', 'b', 'q', 's', 'f']);
export const ROPE_LIMIT = 14;
export const MATCH_SCENES = Object.freeze(['pair', 'question', 'answer', 'result']);

const KNOCKOUT_STAGES = ['q', 's', 'f'];
const MOST_POINTS = 99;
const WINNERS = ['left', 'right', 'draw'];
const READING = Object.freeze({ base: 2500, character: 45, least: 3000, most: 6000, comparing: 10000 });
const CALCULATION = /^\d+ [+−×÷] \d+$/;

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const isInteger = (value, min, max) => Number.isSafeInteger(value) && value >= min && value <= max;
const isText = (value, most) => typeof value === 'string' && value.trim() !== '' && [...value].length <= most;
const isBoolean = (value) => typeof value === 'boolean';
const isCharacter = (value) => CHARACTERS.includes(value);
const isListOf = (value, least, most, test) => Array.isArray(value) && value.length >= least && value.length <= most && value.every(test);
const areDifferent = (values) => new Set(values).size === values.length;

function validMatch(match) {
    return isObject(match)
        && STAGES.includes(match.stage)
        && isInteger(match.of, 1, 15)
        && isInteger(match.number, 1, match.of)
        && isInteger(match.rounds, 1, 15)
        && isInteger(match.round, 0, 99)
        && isBoolean(match.extra);
}

function validSide(side, scene, question) {
    if (!isObject(side)
        || !isCharacter(side.key)
        || !isInteger(side.score, 0, MOST_POINTS)
        || ![side.thinking, side.answered, side.faster].every(isBoolean)
        || (side.thinking && side.answered)) {
        return false;
    }
    if (scene === 'answer') {
        return isInteger(side.pick, 0, question.options.length - 1)
            && side.right === (side.pick === question.correct)
            && (side.right ? isInteger(side.gained, 2, 3) : side.gained === 0);
    }
    return side.pick === null && side.right === null && side.gained === 0;
}

function validQuestion(question, scene) {
    return isObject(question)
        && isText(question.text, 80)
        && isListOf(question.options, 3, 4, (option) => isText(option, 24))
        && isBoolean(question.reading)
        && (scene === 'answer' ? isInteger(question.correct, 0, question.options.length - 1) : question.correct === null);
}

const validRow = (row) => isObject(row)
    && isCharacter(row.key)
    && isInteger(row.played, 0, 3)
    && isInteger(row.won, 0, 3)
    && isInteger(row.drawn, 0, 3)
    && isInteger(row.difference, -3 * MOST_POINTS, 3 * MOST_POINTS)
    && isInteger(row.points, 0, 9)
    && isBoolean(row.through);

const validGroup = (group) => isObject(group)
    && ['a', 'b'].includes(group.name)
    && isListOf(group.rows, 1, 4, validRow);

const validPair = (pair, stages) => isObject(pair)
    && stages.includes(pair.stage)
    && isCharacter(pair.left)
    && isCharacter(pair.right)
    && pair.left !== pair.right;

const validGame = (game) => validPair(game, KNOCKOUT_STAGES)
    && (game.scores === null
        ? game.winner === null
        : isListOf(game.scores, 2, 2, (score) => isInteger(score, 0, MOST_POINTS)) && WINNERS.includes(game.winner));

const GAMES_OF_STAGE = Object.freeze({ q: 4, s: 2, f: 1 });

function validTable(table) {
    return isObject(table)
        && isListOf(table.groups, 0, 2, validGroup)
        && areDifferent(table.groups.map((group) => group.name))
        && areDifferent(table.groups.flatMap((group) => group.rows.map((row) => row.key)))
        && isListOf(table.games, 0, 7, validGame)
        && KNOCKOUT_STAGES.every((stage) => table.games.filter((game) => game.stage === stage).length <= GAMES_OF_STAGE[stage])
        && (table.next === null || validPair(table.next, STAGES));
}

function validClosing(closing) {
    if (!isObject(closing)
        || !(closing.champion === null || isCharacter(closing.champion))
        || !(closing.finalist === null || isCharacter(closing.finalist))
        || (closing.champion === null) !== (closing.finalist === null)
        || !isListOf(closing.half, 0, closing.champion === null ? 0 : 2, isCharacter)
        || !isListOf(closing.month, CHARACTERS.length, CHARACTERS.length,
            (row) => isObject(row) && isCharacter(row.key) && isInteger(row.points, 0, 9999))) {
        return false;
    }
    const placed = [closing.champion, closing.finalist, ...closing.half].filter((key) => key !== null);
    return areDifferent(placed) && areDifferent(closing.month.map((row) => row.key));
}

export function isValidState(state) {
    if (!isObject(state)
        || state.v !== 2
        || !isInteger(state.generation, 0, 0xffff)
        || !isInteger(state.tick, 0, 0xffffffff)
        || !isInteger(state.revision, 0, Number.MAX_SAFE_INTEGER)
        || !LOCALES.includes(state.locale)
        || !SCENES.includes(state.scene)
        || !isBoolean(state.ending)
        || (state.ending && state.scene !== 'closing')
        || !isInteger(state.moment, 0, Number.MAX_SAFE_INTEGER)
        || !isInteger(state.length, 1, Number.MAX_SAFE_INTEGER)) {
        return false;
    }
    const { scene } = state;
    const asks = scene === 'question' || scene === 'answer';
    if (asks ? !validQuestion(state.question, scene) : state.question !== null) {
        return false;
    }
    if (MATCH_SCENES.includes(scene)
        ? !(validMatch(state.match) && [state.left, state.right].every((side) => validSide(side, scene, state.question)) && state.left.key !== state.right.key)
        : [state.match, state.left, state.right].some((value) => value !== null)) {
        return false;
    }
    return (scene === 'result' ? WINNERS.includes(state.winner) : state.winner === null)
        && (scene === 'opening' || scene === 'table' ? validTable(state.table) : state.table === null)
        && (scene === 'closing' ? validClosing(state.closing) : state.closing === null);
}

export function readingTime({ text, options }) {
    if (options.every((option) => CALCULATION.test(option))) {
        return READING.comparing;
    }
    const characters = [...text, ...options.join('')].length;
    return Math.min(READING.most, Math.max(READING.least, READING.base + READING.character * characters));
}

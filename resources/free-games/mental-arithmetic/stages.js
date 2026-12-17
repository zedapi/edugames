export const STAGE_COUNT = 12;

const STAGE_ROWS = [
    [1, 'simple', 1, 3, 3000],
    [2, 'simple', 1, 5, 2000],
    [3, 'simple', 2, 5, 1500],
    [4, 'five', 1, 3, 3000],
    [5, 'five', 1, 5, 2000],
    [6, 'five', 2, 5, 1500],
    [7, 'ten', 1, 3, 3000],
    [8, 'ten', 1, 5, 2000],
    [9, 'ten', 2, 5, 1500],
    [10, 'mix', 1, 5, 2000],
    [11, 'mix', 2, 5, 1500],
    [12, 'mix', 2, 10, 1000],
];

export const STAGES = Object.freeze(STAGE_ROWS.map(([id, law, digits, numbers, pause_ms]) => Object.freeze({
    id,
    law,
    digits,
    numbers,
    pause_ms,
    variant: digits === 2 && numbers === 5 ? 'digits' : 'numbers',
})));

const DRILL_KEYS = ['operation', 'law', 'fiveFormulas', 'tenFormulas', 'numbers', 'digits', 'examples', 'pause_ms'];

const LEGACY_DEFAULT_DRILL = Object.freeze({
    operation: 'addsub',
    law: 'simple',
    fiveFormulas: 'any',
    tenFormulas: 'any',
    numbers: 5,
    digits: 1,
    examples: 10,
    pause_ms: 1000,
});

export function isStageNumber(value) {
    return Number.isInteger(value) && value >= 1 && value <= STAGE_COUNT;
}

export function stageSettings(n) {
    if (!isStageNumber(n)) return null;
    const stage = STAGES[n - 1];

    return {
        operation: 'addsub',
        law: stage.law,
        fiveFormulas: 'any',
        tenFormulas: 'any',
        numbers: stage.numbers,
        digits: stage.digits,
        examples: 10,
        pause_ms: stage.pause_ms,
    };
}

function sameDrill(settings, expected) {
    return Boolean(settings) && DRILL_KEYS.every((key) => settings[key] === expected[key]);
}

export function matchesStage(settings, n) {
    const expected = stageSettings(n);

    return expected !== null && sameDrill(settings, expected);
}

export function matchesLegacyDefaults(settings) {
    return sameDrill(settings, LEGACY_DEFAULT_DRILL);
}

export function nextStage(n) {
    return isStageNumber(n) && n < STAGE_COUNT ? n + 1 : null;
}

export function readPassedStages(raw) {
    let parsed;
    try {
        parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
    } catch (e) {
        return [];
    }
    if (!Array.isArray(parsed)) return [];

    return Array.from(new Set(parsed.filter(isStageNumber))).sort((a, b) => a - b);
}

export function resumeStage(n, passed) {
    if (!isStageNumber(n) || !passed.includes(n)) return n;
    for (let candidate = n + 1; candidate <= STAGE_COUNT; candidate += 1) {
        if (!passed.includes(candidate)) return candidate;
    }

    return n;
}

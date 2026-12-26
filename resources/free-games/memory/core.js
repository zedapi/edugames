export const GAME_TIME_SECONDS = 30;
export const PREP_TIME_SECONDS = 10;

export function sequenceLength(level) {
    return level + 3;
}

export function buildSequence(level) {
    const count = sequenceLength(level);
    const positions = Array.from({ length: 16 }, (_, i) => i).sort(() => Math.random() - 0.5);
    return positions.slice(0, count);
}

export const MP_CORRECT_POINTS = 5;
export const MP_MAX_LEVEL = 10;

export function nextPanelLevel(level) {
    return Math.min(level + 1, MP_MAX_LEVEL);
}

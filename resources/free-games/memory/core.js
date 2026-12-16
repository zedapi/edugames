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

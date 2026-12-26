export const LOOKALIKE_FLAGS = Object.freeze([
    ['ro', 'td'],
    ['id', 'mc'],
    ['id', 'pl'],
    ['mc', 'pl'],
    ['nl', 'lu'],
    ['ie', 'ci'],
    ['sn', 'ml'],
    ['gn', 'ml'],
    ['au', 'nz'],
    ['jo', 'ps'],
    ['sv', 'ni'],
    ['si', 'sk'],
    ['ad', 'md'],
]);

const lookalikeKeys = new Set(LOOKALIKE_FLAGS.flatMap(([one, other]) => [`${one}-${other}`, `${other}-${one}`]));

export function looksAlike(one, other) {
    return lookalikeKeys.has(`${one}-${other}`);
}

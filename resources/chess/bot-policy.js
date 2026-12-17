export const LEVELS = [
    {level: 1, depth: 2, multipv: 8, randomMove: 0.65, scale: 296, movetime: null},
    {level: 2, depth: 5, multipv: 8, randomMove: 0.244, scale: 153, movetime: null},
    {level: 3, depth: 8, multipv: 8, randomMove: 0.075, scale: 81, movetime: null},
    {level: 4, depth: 9, multipv: 3, randomMove: 0.029, scale: 49, movetime: null},
    {level: 5, depth: 10, multipv: 3, randomMove: 0.003, scale: 18, movetime: null},
    {level: 6, depth: 12, multipv: 1, randomMove: 0, scale: 0, movetime: 1000},
];

export const ANALYSIS = {depth: 12, movetime: 500, multipv: 3};

const MATE = 10000;

export function levelConfig(level) {
    const config = LEVELS.find((entry) => entry.level === level);
    if (!config) {
        throw new RangeError('unknown level');
    }
    return config;
}

export function lineScore(line) {
    if (line.mate !== undefined && line.mate !== null) {
        return line.mate > 0 ? MATE - line.mate : -MATE - line.mate;
    }
    return line.cp;
}

export function lastCompletedLines(lines, expected) {
    const byDepth = new Map();
    lines.forEach((line) => {
        if (!byDepth.has(line.depth)) {
            byDepth.set(line.depth, new Map());
        }
        byDepth.get(line.depth).set(line.multipv, line);
    });
    const depths = [...byDepth.keys()].sort((a, b) => b - a);
    const chosen = depths.find((depth) => byDepth.get(depth).size >= expected) ?? depths[0];
    if (chosen === undefined) {
        return [];
    }
    return [...byDepth.get(chosen).values()].sort((a, b) => a.multipv - b.multipv);
}

export function chooseMove({level, lines, legalMoves, random}) {
    const config = levelConfig(level);
    if (legalMoves.length === 0) {
        return null;
    }
    if (config.randomMove > 0 && random() < config.randomMove) {
        return legalMoves[Math.floor(random() * legalMoves.length)];
    }
    const usable = lines.filter((line) => line.pv && line.pv.length > 0);
    if (usable.length === 0) {
        return legalMoves[Math.floor(random() * legalMoves.length)];
    }
    if (config.scale === 0 || usable.length === 1) {
        return usable[0].pv[0];
    }
    const scores = usable.map(lineScore);
    const best = Math.max(...scores);
    const weights = scores.map((score) => Math.exp((score - best) / config.scale));
    const total = weights.reduce((sum, weight) => sum + weight, 0);
    let pick = random() * total;
    for (let index = 0; index < usable.length; index += 1) {
        pick -= weights[index];
        if (pick <= 0) {
            return usable[index].pv[0];
        }
    }
    return usable[usable.length - 1].pv[0];
}

export function mulberry32(seed) {
    let state = seed >>> 0;
    return () => {
        state = (state + 0x6d2b79f5) >>> 0;
        let t = state;
        t = Math.imul(t ^ (t >>> 15), t | 1);
        t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

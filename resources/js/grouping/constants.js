export const TONES = ['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'];

export const BOARD = {
    wideFrom: 1.05,
    column: 0.28,
    columnMin: 210,
    columnForUndo: 350,
    deckFew: 0.36,
    deckMany: 0.32,
    deckLong: 0.46,
    deckTeams: 0.42,
    deckMin: 140,
    deckMax: 340,
    deckFloor: 104,
    trayFloor: 44,
    lowThree: 420,
    longText: 90,
    lineWhole: 390,
    lineColumn: 360,
    control: 44,
    divider: 4,
    teamsWidth: 1024,
    teamsHeight: 600,
    teamsGroups: 4,
};

export const DRAG = {
    pull: 0.3,
    pullMin: 48,
    cone: 0.8,
    aimGroups: 4,
    throwTravel: 40,
    throwSpeed: 0.4,
    throwWindow: 90,
    throwAhead: 180,
    lift: 1.03,
    lean: 6,
    leanPer: 30,
    slack: 24,
    backMs: 200,
    flyMs: 210,
};

export const CHECK = {
    parallel: 3,
    timeoutMs: 15000,
    repeats: [1000, 2000, 4000, 8000],
    rests: [2000, 4000, 8000],
    refusals: 3,
    jitterMs: 600,
    stallMs: 1000,
};

export const ROUND = {
    hearts: 3,
    streakFrom: 3,
    lastSeconds: 10,
    okMs: 900,
    badMs: 500,
    readMs: 1600,
    shakeMs: 170,
    pressGuardMs: 250,
    trayGuardMs: 500,
};

export const CHIP_GAP = 6;

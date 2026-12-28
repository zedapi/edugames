export const CHARACTERS = ['sage', 'counter', 'steady', 'watcher', 'stubborn', 'lucky', 'swift', 'hasty'];

const EMPTY = { match: null, left: null, right: null, question: null, winner: null, table: null, closing: null };
export const LENGTHS = { opening: 90000, pair: 8000, question: 9000, answer: 3500, result: 8000, table: 8000, closing: 40000 };

export const TEXTS = {
    calculation: { text: '36 + 47 = ?', options: ['83', '73', '84', '93'], correct: 0 },
    word: { text: 'Qaysi biri ortiqcha?', options: ["To'g'ri to'rtburchak", 'Uchburchak', 'Santimetr', 'Romb'], correct: 2 },
    three: { text: 'Qaysi biri ortiqcha?', options: ['Merkuriy', 'Uchburchak', 'Venera'], correct: 1 },
    uz: { text: "Qaysi ifodaning qiymati qolgan uchta ifodaning qiymatidan farq qiladi, toping-a?", options: ["Yorug'lik energiyasi bor", "To'g'ri to'rtburchakning", "Issiqlik energiyasi yo'q", "O'lchov birligi bo'lmasa"], correct: 1 },
    en: { text: 'Which expression has a value that is different from the value of the other three', options: ['Electrical energy source', 'Straightforwardnesses ab', 'Chemical energy storages', 'Thermal energy transfers'], correct: 1 },
    ru: { text: 'Значение какого выражения отличается от значения всех трёх остальных выражений??', options: ['Электрическая энергия ЭЭ', 'Числительное порядковое.', 'Достопримечательностями.', 'Существительное в родит.'], correct: 1 },
    de: { text: 'Welche der vier Aufgaben hat ein ganz anderes Ergebnis als die drei anderen hier', options: ['Straßenverkehrsordnungen', 'Rechteck mit vier Seiten', 'Elektrische Energiemenge', 'Geschwindigkeitsmessung.'], correct: 1 },
    es: { text: '¿Qué operación de estas cuatro da un resultado distinto al de las otras tres ya?', options: ['Rectángulo de cuatro lad', 'Energía eléctrica solar.', 'Electrodomésticos nuevos', 'Internacionalizaciones a'], correct: 1 },
};

let tick = 1000000000;

export function stateOf(scene, overrides = {}) {
    tick += 100;
    const length = overrides.length ?? LENGTHS[scene];
    return { v: 2, generation: 7, tick, revision: 3, locale: 'uz', ending: false, scene, moment: Math.floor(length / 2), length, ...EMPTY, ...overrides };
}

export const matchOf = (overrides = {}) => ({ stage: 'a', number: 5, of: 15, round: 7, rounds: 15, extra: false, ...overrides });

export const sideOf = (key, score, overrides = {}) => ({ key, score, thinking: false, answered: false, pick: null, right: null, gained: 0, faster: false, ...overrides });

const asked = ({ text, options }) => ({ id: 'q-1', text, options, correct: null });

export const pair = (left = 'sage', right = 'hasty', overrides = {}) => stateOf('pair', { match: matchOf({ round: 0 }), left: sideOf(left, 0), right: sideOf(right, 0), ...overrides });

export function question(source, step, overrides = {}, scores = [9, 6], keys = ['sage', 'hasty']) {
    const sides = {
        reading: [{}, {}],
        thinking: [{ thinking: true }, { thinking: true }],
        half: [{ thinking: true }, { answered: true, faster: true }],
        answered: [{ answered: true }, { answered: true, faster: true }],
    }[step];
    return stateOf('question', {
        moment: step === 'reading' ? 1400 : 6800,
        match: matchOf(),
        left: sideOf(keys[0], scores[0], sides[0]),
        right: sideOf(keys[1], scores[1], sides[1]),
        question: { ...asked(source), reading: step === 'reading' },
        ...overrides,
    });
}

export function answer(source, outcome, overrides = {}, scores = [9, 6], keys = ['sage', 'hasty']) {
    const wrong = (source.correct + 1) % source.options.length;
    const other = (source.correct + 2) % source.options.length;
    const picks = { both: [source.correct, source.correct], left: [source.correct, wrong], right: [wrong, source.correct], none: [wrong, other], same: [wrong, wrong] }[outcome];
    const sides = picks.map((pick, index) => {
        const right = pick === source.correct;
        const faster = index === 1;
        const gained = right ? 2 + Number(faster && outcome === 'both') : 0;
        return sideOf(keys[index], scores[index] + gained, { answered: true, pick, right, gained, faster });
    });
    return stateOf('answer', {
        match: matchOf(),
        left: sides[0],
        right: sides[1],
        question: { ...asked(source), correct: source.correct, reading: false },
        ...overrides,
    });
}

export function result(winner, scores, match = {}, overrides = {}, keys = ['sage', 'hasty']) {
    return stateOf('result', { match: matchOf({ round: 15, ...match }), left: sideOf(keys[0], scores[0]), right: sideOf(keys[1], scores[1]), winner, ...overrides });
}

const row = (key, played, won, drawn, difference, through = false) => ({ key, played, won, drawn, difference, points: won * 3 + drawn, through });

const GROUPS = (through) => [
    { name: 'a', rows: [row('sage', 3, 3, 0, 24, through), row('swift', 3, 1, 1, 3, through), row('watcher', 3, 1, 1, -5), row('stubborn', 3, 0, 0, -22)] },
    { name: 'b', rows: [row('counter', 3, 2, 1, 16, through), row('steady', 3, 2, 0, 11, through), row('hasty', 3, 1, 0, -9), row('lucky', 3, 0, 1, -18)] },
];

const LEVEL = () => [
    { name: 'a', rows: [row('sage', 3, 2, 1, 12, true), row('watcher', 3, 1, 1, -4, true), row('swift', 3, 1, 1, -4), row('stubborn', 3, 0, 1, -4)] },
    { name: 'b', rows: [row('counter', 3, 2, 1, 16, true), row('steady', 3, 2, 0, 11, true), row('hasty', 3, 1, 0, -9), row('lucky', 3, 0, 1, -18)] },
];

const START = () => [
    { name: 'a', rows: ['stubborn', 'watcher', 'swift', 'sage'].map((key) => row(key, 0, 0, 0, 0)) },
    { name: 'b', rows: ['hasty', 'lucky', 'counter', 'steady'].map((key) => row(key, 0, 0, 0, 0)) },
];

const game = (stage, left, right, scores = null) => ({ stage, left, right, scores, winner: scores === null ? null : scores[0] > scores[1] ? 'left' : 'right' });

export const TABLES = {
    start: { groups: START(), games: [], next: { left: 'sage', right: 'hasty', stage: 'a' } },
    groups: { groups: GROUPS(false), games: [], next: { left: 'counter', right: 'steady', stage: 'b' } },
    halves: { groups: GROUPS(true), games: [game('s', 'sage', 'steady'), game('s', 'counter', 'swift')], next: { left: 'sage', right: 'steady', stage: 's' } },
    final: { groups: GROUPS(true), games: [game('s', 'sage', 'steady', [24, 21]), game('s', 'counter', 'swift', [17, 26]), game('f', 'sage', 'swift')], next: { left: 'sage', right: 'swift', stage: 'f' } },
    eight: {
        groups: [],
        games: [game('q', 'sage', 'watcher', [24, 21]), game('q', 'stubborn', 'swift', [17, 26]), game('q', 'counter', 'hasty', [22, 9]), game('q', 'steady', 'lucky', [15, 14]), game('s', 'sage', 'swift'), game('s', 'counter', 'steady')],
        next: { left: 'sage', right: 'swift', stage: 's' },
    },
    eightStart: { groups: [], games: [game('q', 'sage', 'watcher'), game('q', 'stubborn', 'swift'), game('q', 'counter', 'hasty'), game('q', 'steady', 'lucky')], next: { left: 'sage', right: 'watcher', stage: 'q' } },
    four: { groups: [], games: [game('s', 'watcher', 'stubborn', [24, 21]), game('s', 'counter', 'swift')], next: { left: 'counter', right: 'swift', stage: 's' } },
    level: { groups: LEVEL(), games: [game('s', 'sage', 'steady'), game('s', 'counter', 'watcher')], next: { left: 'sage', right: 'steady', stage: 's' } },
    levelFirst: { groups: [LEVEL()[0], GROUPS(false)[1]].map((group, index) => (index ? { ...group, rows: group.rows.map((own) => ({ ...own, played: 2 })) } : group)), games: [], next: { left: 'counter', right: 'steady', stage: 'b' } },
    empty: { groups: [], games: [], next: null },
};

export const opening = (moment, overrides = {}) => stateOf('opening', { moment, table: TABLES.start, ...overrides });

export const table = (name, overrides = {}) => stateOf('table', { table: TABLES[name], ...overrides });

const MONTH = [['swift', 38], ['sage', 31], ['steady', 22], ['counter', 22], ['hasty', 13], ['stubborn', 9], ['watcher', 6], ['lucky', 0]].map(([key, points]) => ({ key, points }));

export const closing = (overrides = {}) => stateOf('closing', { closing: { champion: 'swift', finalist: 'sage', half: ['steady', 'counter'], month: MONTH }, ...overrides });

export const farewell = (overrides = {}) => stateOf('closing', { length: 10000, closing: { champion: null, finalist: null, half: [], month: MONTH }, ...overrides });

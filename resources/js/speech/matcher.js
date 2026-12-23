const RULES = {
    uz: {
        apostrophes: ['\u02bb', '\u02bc', '\u2018', '\u2019', '\u2032', '\u00b4', '\u02b9', '`'],
        suffixes: [
            'larning', 'lari', 'ning', 'lar', 'ini', 'iga', 'dan', 'da', 'ga', 'ni',
            'si', 'im', 'ing', 'lik', 'i',
        ],
        ones: ['nol', 'bir', 'ikki', 'uch', "to'rt", 'besh', 'olti', 'yetti', 'sakkiz', "to'qqiz"],
        tens: ['', "o'n", 'yigirma', "o'ttiz", 'qirq', 'ellik', 'oltmish', 'yetmish', 'sakson', "to'qson"],
        scales: [[1000000000, 'milliard'], [1000000, 'million'], [1000, 'ming'], [100, 'yuz']],
    },
};

export const DEFAULT_LIMITS = {
    window: 4,
    span: 3,
    ratio: 0.75,
    stemFloor: 4,
    stems: true,
    reanchorAfter: 3,
    anchor: 2,
};

export function rulesFor(language) {
    return RULES[language] || null;
}

function numberWords(value, rules) {
    if (value < 10) {
        return [rules.ones[value]];
    }
    if (value < 100) {
        const tens = Math.floor(value / 10);
        const ones = value % 10;

        return ones ? [rules.tens[tens], rules.ones[ones]] : [rules.tens[tens]];
    }
    for (const [scale, name] of rules.scales) {
        if (value >= scale) {
            const count = Math.floor(value / scale);
            const rest = value % scale;
            const head = (scale === 100 && count === 1 ? [] : numberWords(count, rules)).concat([name]);

            return rest ? head.concat(numberWords(rest, rules)) : head;
        }
    }

    return [rules.ones[0]];
}

export function spellNumber(value, language = 'uz') {
    const rules = rulesFor(language);

    return rules ? numberWords(value, rules) : [String(value)];
}

function fold(text, rules) {
    let folded = String(text).normalize('NFC').toLowerCase();
    for (const mark of rules.apostrophes) {
        folded = folded.split(mark).join("'");
    }

    return folded;
}

function normalise(token, rules) {
    const spelled = fold(token, rules).replace(/\d+/g, (digits) => numberWords(Number(digits), rules).join(' '));

    return spelled.replace(/[^\p{L}\p{N}']+/gu, '');
}

export function boardWords(body, language = 'uz') {
    const rules = rulesFor(language) || RULES.uz;
    const words = [];
    for (const line of fold(body, rules).split('\n')) {
        for (const chunk of line.split(/\s+/)) {
            if (/[\p{L}\p{N}]/u.test(chunk)) {
                words.push(chunk);
            }
        }
    }

    return words;
}

export function passageForms(words, language = 'uz') {
    const rules = rulesFor(language) || RULES.uz;

    return words.map((word) => normalise(word, rules));
}

export function heardWords(text, language = 'uz') {
    const rules = rulesFor(language) || RULES.uz;

    return fold(text, rules)
        .split(/\s+/)
        .map((part) => normalise(part, rules))
        .filter((token) => token.length > 0);
}

function ratio(left, right) {
    if (!left || !right) {
        return 0;
    }
    let previous = Array.from({ length: right.length + 1 }, (_, index) => index);
    for (let index = 1; index <= left.length; index += 1) {
        const current = [index];
        for (let position = 1; position <= right.length; position += 1) {
            current.push(Math.min(
                previous[position] + 1,
                current[position - 1] + 1,
                previous[position - 1] + (left[index - 1] === right[position - 1] ? 0 : 1),
            ));
        }
        previous = current;
    }

    return 1 - previous[right.length] / Math.max(left.length, right.length);
}

function stem(word, rules) {
    for (const suffix of rules.suffixes) {
        if (word.endsWith(suffix) && word.length - suffix.length >= 1) {
            return word.slice(0, word.length - suffix.length);
        }
    }

    return word;
}

function acceptable(passage, heard, limits, rules) {
    if (passage === heard) {
        return true;
    }
    if (limits.ratio < 1 && ratio(passage, heard) >= limits.ratio) {
        return true;
    }
    if (!limits.stems) {
        return false;
    }
    const rooted = stem(passage, rules);

    return rooted.length >= limits.stemFloor && rooted === stem(heard, rules);
}

function spans(limits) {
    const pairs = [[1, 1]];
    for (let width = 2; width <= limits.span; width += 1) {
        pairs.push([width, 1]);
        pairs.push([1, width]);
    }

    return pairs;
}

function findMatch(words, cursor, heard, at, limits, rules) {
    for (let offset = 0; offset < limits.window; offset += 1) {
        const start = cursor + offset;
        if (start >= words.length) {
            return null;
        }
        for (const [passageSpan, heardSpan] of spans(limits)) {
            if (start + passageSpan > words.length || at + heardSpan > heard.length) {
                continue;
            }
            const left = words.slice(start, start + passageSpan).join('');
            const right = heard.slice(at, at + heardSpan).join('');
            if (acceptable(left, right, limits, rules)) {
                return { start, passageSpan, heardSpan };
            }
        }
    }

    return null;
}

function findAnchor(words, cursor, heard, at, limits, rules) {
    if (at + limits.anchor > heard.length) {
        return null;
    }
    for (let start = cursor; start <= words.length - limits.anchor; start += 1) {
        let every = true;
        for (let step = 0; step < limits.anchor; step += 1) {
            if (!acceptable(words[start + step], heard[at + step], limits, rules)) {
                every = false;
                break;
            }
        }
        if (every) {
            return start;
        }
    }

    return null;
}

export function matchStream(words, heard, limits = DEFAULT_LIMITS, options = {}) {
    const rules = rulesFor(options.language || 'uz') || RULES.uz;
    const reanchor = options.reanchor !== false;
    const run = {
        greened: new Set(),
        // Words the cursor moved past without matching: an omission or a substitution, which
        // the curriculum-based measurement convention counts as an error. Text the reading
        // never reached is not in here, because nothing passed it.
        missed: new Set(),
        matched: 0,
        dropped: 0,
        reanchors: 0,
        cursor: options.start || 0,
    };
    let at = 0;
    let pending = [];
    while (at < heard.length) {
        const found = findMatch(words, run.cursor, heard, at, limits, rules);
        if (found) {
            for (let index = run.cursor; index < found.start; index += 1) {
                run.missed.add(index);
            }
            for (let index = found.start; index < found.start + found.passageSpan; index += 1) {
                run.greened.add(index);
            }
            run.cursor = found.start + found.passageSpan;
            run.matched += found.heardSpan;
            run.dropped += pending.length;
            pending = [];
            at += found.heardSpan;
            continue;
        }
        pending.push(at);
        at += 1;
        if (!reanchor || pending.length < limits.reanchorAfter) {
            continue;
        }
        let anchored = false;
        for (let position = 0; position < pending.length; position += 1) {
            const start = findAnchor(words, run.cursor + 1, heard, pending[position], limits, rules);
            if (start === null) {
                continue;
            }
            for (let index = run.cursor; index < start; index += 1) {
                run.missed.add(index);
            }
            for (let index = start; index < start + limits.anchor; index += 1) {
                run.greened.add(index);
            }
            run.cursor = start + limits.anchor;
            run.matched += limits.anchor;
            run.dropped += position;
            run.reanchors += 1;
            at = pending[position] + limits.anchor;
            pending = [];
            anchored = true;
            break;
        }
        if (!anchored && pending.length) {
            run.dropped += 1;
            pending.shift();
        }
    }
    run.dropped += pending.length;
    for (const index of run.greened) {
        run.missed.delete(index);
    }

    return run;
}

export function createMatcher({ words, limits = DEFAULT_LIMITS, language = 'uz' }) {
    const forms = passageForms(words, language);
    const settled = new Set();
    const settledMissed = new Set();
    let settledCursor = 0;
    let committed = [];
    let provisional = [];

    const run = () => matchStream(forms, committed.concat(provisional), limits, {
        language,
        start: settledCursor,
    });

    const state = { greened: new Set(settled), missed: new Set(settledMissed), cursor: settledCursor };

    const recompute = () => {
        const result = run();
        state.greened = new Set([...settled, ...result.greened]);
        state.missed = new Set([...settledMissed, ...result.missed]);
        for (const index of state.greened) {
            state.missed.delete(index);
        }
        state.cursor = Math.max(settledCursor, result.cursor);

        return state;
    };

    return {
        get words() {
            return forms;
        },
        get marks() {
            return [...state.greened].sort((left, right) => left - right);
        },
        get misses() {
            return [...state.missed].sort((left, right) => left - right);
        },
        get cursor() {
            return state.cursor;
        },
        commit(text) {
            committed = committed.concat(heardWords(text, language));
            provisional = [];

            return recompute();
        },
        partial(text) {
            provisional = heardWords(text, language);

            return recompute();
        },
        replace(text) {
            committed = heardWords(text, language);
            provisional = [];

            return recompute();
        },
        seal() {
            const result = run();
            for (const index of result.greened) {
                settled.add(index);
                settledMissed.delete(index);
            }
            for (const index of result.missed) {
                if (! settled.has(index)) {
                    settledMissed.add(index);
                }
            }
            settledCursor = Math.max(settledCursor, result.cursor);
            committed = [];
            provisional = [];

            return recompute();
        },
    };
}

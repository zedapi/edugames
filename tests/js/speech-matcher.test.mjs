import {test} from 'node:test';
import assert from 'node:assert/strict';
import {
    DEFAULT_LIMITS,
    boardWords,
    createMatcher,
    heardWords,
    matchStream,
    passageForms,
    spellNumber,
} from '../../resources/js/speech/matcher.js';

const EXACT = {...DEFAULT_LIMITS, span: 1, ratio: 1, stems: false};

function green(passage, spoken, limits = DEFAULT_LIMITS, reanchor = true) {
    const words = passageForms(boardWords(passage));

    return matchStream(words, heardWords(spoken), limits, {reanchor});
}

function indexes(run) {
    return [...run.greened].sort((left, right) => left - right);
}

test('the board numbers only markable chunks', () => {
    assert.deepEqual(boardWords("Bir ikki, — uch\n\nto'rt."), ['bir', 'ikki,', 'uch', "to'rt."]);
});

test('every apostrophe form folds to one', () => {
    assert.deepEqual(indexes(green('To\u02bbrt o\u2019n', "to'rt o'n")), [0, 1]);
});

test('one recognised token covers several passage words', () => {
    assert.deepEqual(indexes(green("Bugun o'n ikki kitob bor", 'bugun 12 kitob bor')), [0, 1, 2, 3, 4]);
});

test('several recognised tokens cover one passage word', () => {
    assert.deepEqual(indexes(green('Bayroq qizil-oq rangda', 'bayroq qizil oq rangda')), [0, 1, 2]);
});

test('an eaten suffix still greens the word', () => {
    assert.deepEqual(indexes(green('Uning kitobi stolda', 'uning kitob stolda')), [0, 1, 2]);
});

test('the stem rule is the only thing that greens a long suffix', () => {
    const fuzzyOnly = {...DEFAULT_LIMITS, stems: false};
    assert.ok(green('Kitoblarning sahifasi', 'kitob sahifa').greened.has(0));
    assert.ok(!green('Kitoblarning sahifasi', 'kitob sahifa', fuzzyOnly).greened.has(0));
});

test('a short stem does not green a different word', () => {
    assert.ok(!green('Katta uyi bor', "katta tog' bor").greened.has(1));
});

test('the exact matcher refuses what fuzzy accepts', () => {
    assert.deepEqual(indexes(green('Uning kitobi stolda', 'uning kitob stolda', EXACT)), [0, 2]);
});

test('a word matching nothing is dropped, not marked', () => {
    const run = green('Bir ikki uch', 'bir samolyot ikki uch');
    assert.deepEqual(indexes(run), [0, 1, 2]);
    assert.equal(run.dropped, 1);
});

test('a skipped line strands the cursor without the re-anchor', () => {
    const passage = "bir ikki uch to'rt besh olti yetti sakkiz to'qqiz o'n yuz ming tosh daraxt kitob";
    const spoken = 'bir ikki uch tosh daraxt kitob';
    assert.deepEqual(indexes(green(passage, spoken, DEFAULT_LIMITS, false)), [0, 1, 2]);
    const recovered = green(passage, spoken).greened;
    for (const index of [12, 13, 14]) {
        assert.ok(recovered.has(index), `index ${index} is not recovered`);
    }
    for (const index of [4, 5, 6, 7, 8, 9]) {
        assert.ok(!recovered.has(index), `index ${index} was greened by the jump`);
    }
});

test('the re-anchor does not fire before its threshold', () => {
    const run = green("bir ikki uch to'rt besh olti yetti sakkiz", 'bir ikki samolyot sakkiz');
    assert.equal(run.reanchors, 0);
    assert.ok(!run.greened.has(7));
});

test('numbers are spelled the way the board writes them', () => {
    assert.deepEqual(spellNumber(12), ["o'n", 'ikki']);
    assert.deepEqual(spellNumber(2019), ['ikki', 'ming', "o'n", "to'qqiz"]);
    assert.deepEqual(spellNumber(100), ['yuz']);
    assert.deepEqual(spellNumber(0), ['nol']);
});

test('a partial paints and a later partial retracts what it painted', () => {
    const matcher = createMatcher({words: boardWords('Bir ikki uch')});
    matcher.partial('bir ikki');
    assert.deepEqual(matcher.marks, [0, 1]);
    matcher.partial('bir');
    assert.deepEqual(matcher.marks, [0]);
});

test('a commit keeps what a later partial no longer carries', () => {
    const matcher = createMatcher({words: boardWords('Bir ikki uch')});
    matcher.commit('bir ikki');
    matcher.partial('');
    assert.deepEqual(matcher.marks, [0, 1]);
});

test('a replace rewrites this session and keeps the marks made before the drop', () => {
    const matcher = createMatcher({words: boardWords('Bir ikki uch kitob bor')});
    matcher.commit('bir ikki');
    matcher.seal();
    matcher.commit('uch kitob');
    assert.deepEqual(matcher.marks, [0, 1, 2, 3]);
    matcher.replace('uch');
    assert.deepEqual(matcher.marks, [0, 1, 2]);
});

test('a sealed session keeps its cursor for the one that follows', () => {
    const matcher = createMatcher({words: boardWords('Bir ikki uch bir ikki')});
    matcher.commit('bir ikki');
    matcher.seal();
    assert.equal(matcher.cursor, 2);
    matcher.commit('bir ikki');
    assert.deepEqual(matcher.marks, [0, 1, 3, 4]);
});

test('a word the cursor passed over is a miscue, not a silent pass', () => {
    const run = green("Bir ikki uch to'rt", "bir uch to'rt");
    assert.deepEqual(indexes(run), [0, 2, 3]);
    assert.deepEqual([...run.missed].sort((left, right) => left - right), [1]);
});

test('text the reading never reached is not a miscue', () => {
    const run = green("Bir ikki uch to'rt besh olti", 'bir ikki');
    assert.deepEqual(indexes(run), [0, 1]);
    assert.deepEqual([...run.missed], []);
});

test('the line a re-anchor steps over is marked, and no word is both read and passed', () => {
    const passage = "bir ikki uch to'rt besh olti yetti sakkiz to'qqiz o'n yuz ming tosh daraxt kitob";
    const run = green(passage, 'bir ikki uch tosh daraxt kitob');
    const missed = [...run.missed].sort((left, right) => left - right);
    assert.deepEqual(missed, [3, 4, 5, 6, 7, 8, 9, 10, 11]);
    assert.equal(missed.some((index) => run.greened.has(index)), false);
});

test('a miscue the next audio explains is taken back', () => {
    const matcher = createMatcher({words: boardWords("Bir ikki uch to'rt")});
    matcher.partial("bir to'rt");
    assert.deepEqual(matcher.misses, [1, 2]);
    matcher.partial("bir ikki uch to'rt");
    assert.deepEqual(matcher.misses, []);
    assert.deepEqual(matcher.marks, [0, 1, 2, 3]);
});

test('a sealed session keeps the words it marked as passed over', () => {
    const matcher = createMatcher({words: boardWords('Bir ikki uch kitob bor')});
    matcher.commit('bir uch');
    assert.deepEqual(matcher.misses, [1]);
    matcher.seal();
    matcher.commit('kitob bor');
    assert.deepEqual(matcher.marks, [0, 2, 3, 4]);
    assert.deepEqual(matcher.misses, [1]);
});

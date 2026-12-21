<?php

use App\Services\Reading\UzbekSyllableSplitter;

function syllables(string $word): string
{
    return implode('-', UzbekSyllableSplitter::split($word));
}

it('divides the words the brief works through', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['salom', 'sa-lom'],
    ['yaxshimisan', 'yax-shi-mi-san'],
    ['maktab', 'mak-tab'],
    ['issiq', 'is-siq'],
    ['ona', 'o-na'],
    ["ko'ngil", "ko'-ngil"],
    ["yong'oq", "yon-g'oq"],
    ["qo'ng'iroq", "qo'n-g'i-roq"],
    ["ma'no", "ma'-no"],
    ["san'at", "san'-at"],
    ['maosh', 'ma-osh'],
    ['oila', 'o-i-la'],
    ['traktor', 'trak-tor'],
    ['Shahar', 'Sha-har'],
    ['salom,', 'sa-lom,'],
]);

it('places the boundary by the number of consonants between two vowels', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['dala', 'da-la'],
    ['bola', 'bo-la'],
    ['saodat', 'sa-o-dat'],
    ['shoir', 'sho-ir'],
    ['doim', 'do-im'],
    ['oltin', 'ol-tin'],
    ['bormoq', 'bor-moq'],
    ['aytdi', 'ayt-di'],
    ['balldan', 'ball-dan'],
    ['transport', 'trans-port'],
    ['instrument', 'inst-ru-ment'],
]);

it('closes the syllable on a tutuq belgisi', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ["in'om", "in'-om"],
    ["mash'al", "mash'-al"],
    ["a'zo", "a'-zo"],
    ["mas'ul", "mas'-ul"],
]);

it('leaves a word with one vowel whole, word-initial cluster or not', function (string $word): void {
    expect(syllables($word))->toBe($word);
})->with(['stol', 'plan', 'shkaf', 'non', '25', 'psst']);

it('reads n plus g as two sounds at a suffix seam', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['hisobingiz', 'hi-so-bin-giz'],
    ["bo'lsangiz", "bo'l-san-giz"],
    ['darslaringizni', 'dars-la-rin-giz-ni'],
    ['bugungi', 'bu-gun-gi'],
    ['oldingi', 'ol-din-gi'],
    ['ertangi', 'er-tan-gi'],
    ['boshlangan', 'bosh-lan-gan'],
    ['ishonganda', 'i-shon-gan-da'],
    ['foydalanguncha', 'foy-da-lan-gun-cha'],
    ['bunga', 'bun-ga'],
    ['insonga', 'in-son-ga'],
]);

it('reads ng as one sound inside a stem and at the end of a word', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['dengiz', 'de-ngiz'],
    ['singil', 'si-ngil'],
    ['yangi', 'ya-ngi'],
    ['angladi', 'ang-la-di'],
    ['changlash', 'chang-lash'],
    ['ayting', 'ay-ting'],
    ['bizning', 'biz-ning'],
    ['bolaning', 'bo-la-ning'],
    ['rangga', 'rang-ga'],
    ['tongga', 'tong-ga'],
]);

it('keeps a stem that ends in ng one sound before a vowel-initial suffix', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['tongi', 'to-ngi'],
    ['rangi', 'ra-ngi'],
    ['kengaytiring', 'ke-ngay-ti-ring'],
    ['tungi', 'tun-gi'],
]);

it('reads the seam the owner settled on 2026-12-20', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['yengil', 'yen-gil'],
    ['yengillik', 'yen-gil-lik'],
    ['reyting', 'rey-ting'],
    ['reytingi', 'rey-tin-gi'],
    ['reytingingiz', 'rey-tin-gin-giz'],
    ['tanga', 'tan-ga'],
    ['tangani', 'tan-ga-ni'],
]);

// The owner settled the shape on 2026-12-21: `ng` opens a syllable when a vowel follows
// it and closes one when a consonant or the word end does. The brief's class list named
// only the second half, so `ingichka` belonged to neither class.
it('reads an n+g pair before a vowel as a seam and before a consonant as one sound', function (string $word, string $expected): void {
    expect(syllables($word))->toBe($expected);
})->with([
    ['ingichka', 'in-gich-ka'],
    ['ingliz', 'ing-liz'],
    ['anglatmaydi', 'ang-lat-may-di'],
    ['changlash', 'chang-lash'],
]);

// The owner divides this compound as qi-zil-o'n-gach, on the qizil + o'ngach seam. The
// splitter has no compound lexicon, so it opens the syllable at the single consonant.
it('divides a compound only by its letters', function (): void {
    expect(syllables("qizilo'ngach"))->toBe("qi-zi-lo'n-gach");
});

it('divides ingichka the way the stem list does not yet cover', function (): void {
    expect(syllables('ingichka'))->toBe('in-gich-ka');
});

it('reattaches punctuation and keeps the original case', function (): void {
    expect(syllables('"Salom!'))->toBe('"Sa-lom!');
    expect(syllables('Chiroyli'))->toBe('Chi-roy-li');
    expect(implode('', UzbekSyllableSplitter::split('«yaxshimisan»,')))->toBe('«yaxshimisan»,');
});

it('offers the split for Uzbek only', function (): void {
    expect(UzbekSyllableSplitter::supports('uz'))->toBeTrue();

    foreach (['en', 'ru', 'de', 'es', null, ''] as $language) {
        expect(UzbekSyllableSplitter::supports($language))->toBeFalse();
    }
});

it('keeps a token that carries its own divider whole', function (): void {
    expect(UzbekSyllableSplitter::split('qip-qizil'))->toBe(['qip-qizil'])
        ->and(UzbekSyllableSplitter::split('ikki-uch'))->toBe(['ikki-uch'])
        ->and(UzbekSyllableSplitter::split('bir-biriga'))->toBe(['bir-biriga']);
});

it('keeps a token longer than the grapheme ceiling whole', function (): void {
    $longest = 'foydalanuvchilarning';
    $overCeiling = str_repeat('ang', 20);

    expect(mb_strlen($longest))->toBeLessThanOrEqual(48)
        ->and(UzbekSyllableSplitter::split($longest))->not->toBe([$longest])
        ->and(mb_strlen($overCeiling))->toBeGreaterThan(48)
        ->and(UzbekSyllableSplitter::split($overCeiling))->toBe([$overCeiling]);
});

<?php

use App\Services\Games\FlagGameDatasetService;

const FLAG_PICTURE_MAX_SENT_BYTES = 60_000;

/**
 * @return array<int, string>
 */
function flagPictureProblems(string $svg): array
{
    $document = new DOMDocument;

    if (! @$document->loadXML($svg, LIBXML_NONET)) {
        return ['not valid XML'];
    }

    $root = $document->documentElement;
    $problems = [];

    if ($document->doctype !== null) {
        $problems[] = 'doctype';
    }

    if ($root->localName !== 'svg') {
        $problems[] = 'root is '.$root->localName;
    }

    foreach (['viewBox', 'width', 'height'] as $attribute) {
        if (trim($root->getAttribute($attribute)) === '') {
            $problems[] = 'no '.$attribute;
        }
    }

    foreach ($document->getElementsByTagName('*') as $element) {
        if (in_array(strtolower($element->localName), ['script', 'foreignobject', 'image', 'iframe', 'animate', 'set', 'a'], true)) {
            $problems[] = 'element '.$element->localName;
        }

        if (strtolower($element->localName) === 'style' && preg_match('/@import|url\(\s*["\']?(?!#)/i', $element->textContent) === 1) {
            $problems[] = 'style loads a file';
        }

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->localName);

            if (str_starts_with($name, 'on')) {
                $problems[] = 'event '.$name;
            }

            if ($name === 'href' && ! str_starts_with(trim($attribute->value), '#')) {
                $problems[] = 'link '.$attribute->value;
            }

            if (preg_match('/url\(\s*["\']?(?!#)/i', $attribute->value) === 1) {
                $problems[] = 'url in '.$name;
            }
        }
    }

    if (strlen((string) gzencode($svg, 9)) > FLAG_PICTURE_MAX_SENT_BYTES) {
        $problems[] = 'over '.FLAG_PICTURE_MAX_SENT_BYTES.' bytes as sent';
    }

    return array_values(array_unique($problems));
}

it('ships one clean picture for every country of the flags game', function (): void {
    $flags = app(FlagGameDatasetService::class)->forLocale('en');
    $problems = [];
    $folders = [];

    foreach ($flags as $flag) {
        $path = (string) parse_url($flag['image'], PHP_URL_PATH);
        $file = public_path(ltrim($path, '/'));
        $folders[dirname($path)] = true;

        expect(basename($path, '.svg'))->toBe($flag['code']);

        $found = is_file($file) ? flagPictureProblems((string) file_get_contents($file)) : ['missing'];

        if ($found !== []) {
            $problems[$flag['code']] = $found;
        }
    }

    expect($flags)->toHaveCount(200)
        ->and($problems)->toBe([])
        ->and($folders)->toHaveCount(1)
        ->and(array_key_first($folders))->toMatch('#^/assets/free-games/flags/world-[0-9a-f]{7}$#')
        ->and(glob(public_path(ltrim((string) array_key_first($folders), '/')).'/*.svg'))->toHaveCount(200)
        ->and((string) file_get_contents(public_path(ltrim((string) array_key_first($folders), '/')).'/SOURCE.md'))
        ->toContain('github.com/hampusborgos/country-flags')
        ->toContain('`'.str_replace('world-', '', basename((string) array_key_first($folders))));
});

it('finds each thing a flag picture may not hold', function (string $svg, string $problem): void {
    expect(flagPictureProblems($svg))->toContain($problem);
})->with([
    'a script' => ['<svg xmlns="http://www.w3.org/2000/svg" width="3" height="2" viewBox="0 0 3 2"><script/></svg>', 'element script'],
    'a foreign object' => ['<svg xmlns="http://www.w3.org/2000/svg" width="3" height="2" viewBox="0 0 3 2"><foreignObject/></svg>', 'element foreignObject'],
    'an event' => ['<svg xmlns="http://www.w3.org/2000/svg" width="3" height="2" viewBox="0 0 3 2" onload="x()"/>', 'event onload'],
    'a foreign link' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="3" height="2" viewBox="0 0 3 2"><use xlink:href="//example.com/a.svg#a"/></svg>', 'link //example.com/a.svg#a'],
    'no viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" width="3" height="2"/>', 'no viewBox'],
]);

it('gives the long official names their common form in every language', function (string $code, array $names): void {
    foreach ($names as $locale => $name) {
        $flags = collect(app(FlagGameDatasetService::class)->forLocale($locale))->pluck('name', 'code');

        expect($flags[$code])->toBe($name);
    }
})->with([
    ['hk', ['uz' => 'Gonkong', 'ru' => 'Гонконг', 'en' => 'Hong Kong', 'de' => 'Hongkong', 'es' => 'Hong Kong']],
    ['mo', ['uz' => 'Makao', 'ru' => 'Макао', 'en' => 'Macau', 'de' => 'Macau', 'es' => 'Macao']],
    ['ps', ['uz' => 'Falastin', 'ru' => 'Палестина', 'en' => 'Palestine', 'de' => 'Palästina', 'es' => 'Palestina']],
    ['fm', ['uz' => 'Mikroneziya', 'ru' => 'Микронезия', 'en' => 'Micronesia', 'de' => 'Mikronesien', 'es' => 'Micronesia']],
    ['cg', ['uz' => 'Kongo (Brazzavil)', 'ru' => 'Конго (Браззавиль)', 'en' => 'Congo (Brazzaville)', 'de' => 'Kongo (Brazzaville)', 'es' => 'Congo (Brazzaville)']],
    ['cd', ['uz' => 'Kongo (Kinshasa)', 'ru' => 'Конго (Киншаса)', 'en' => 'Congo (Kinshasa)', 'de' => 'Kongo (Kinshasa)', 'es' => 'Congo (Kinshasa)']],
]);

it('writes the Uzbek country names with the plain apostrophe', function (): void {
    $names = array_column(app(FlagGameDatasetService::class)->forLocale('uz'), 'name', 'code');

    expect($names['us'])->toBe("Amerika Qo'shma Shtatlari")
        ->and($names['sz'])->toBe('Esvatini')
        ->and(array_filter($names, fn (string $name): bool => preg_match('/[\x{2018}\x{2019}\x{02BB}\x{02BC}]/u', $name) === 1))->toBe([]);
});

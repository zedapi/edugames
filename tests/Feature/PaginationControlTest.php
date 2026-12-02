<?php

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\View;

function paginationHtml(int $current, int $last, int $perPage = 12): string
{
    $paginator = new LengthAwarePaginator(
        range(1, $perPage),
        $last * $perPage,
        $perPage,
        $current,
        ['path' => '/uz/games/tug-of-war']
    );

    return View::make('vendor.pagination.edugames', ['paginator' => $paginator, 'elements' => []])->render();
}

function paginationXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    return new DOMXPath($document);
}

it('answers a long set with at most nine controls instead of Laravel\'s twelve numbers', function (): void {
    $xpath = paginationXpath(paginationHtml(current: 1, last: 223));

    $wide = $xpath->query('//li[contains(@class, "sm:block")]');
    $compact = $xpath->query('//li[contains(@class, "sm:hidden")]');
    $arrows = $xpath->query('//li[not(@class)]');

    expect($wide->length + $arrows->length)->toBeLessThanOrEqual(9)
        ->and($compact->length)->toBe(3)
        ->and($arrows->length)->toBe(2)
        ->and($wide->length)->toBeLessThanOrEqual(7);
});

it('gives the compact form a jump to the first and the last page, and only the compact form', function (): void {
    $xpath = paginationXpath(paginationHtml(current: 120, last: 223));

    $first = $xpath->query('//a[@aria-label='.json_encode(__('pagination.first')).']');
    $last = $xpath->query('//a[@aria-label='.json_encode(__('pagination.last')).']');

    expect($first->length)->toBe(1)
        ->and($last->length)->toBe(1)
        ->and($first->item(0)->getAttribute('href'))->toContain('page=1')
        ->and($last->item(0)->getAttribute('href'))->toContain('page=223')
        ->and($first->item(0)->parentNode->getAttribute('class'))->toContain('sm:hidden')
        ->and($last->item(0)->parentNode->getAttribute('class'))->toContain('sm:hidden');
});

it('mutes the jump a reader is already standing on', function (): void {
    $onFirst = paginationXpath(paginationHtml(current: 1, last: 223));
    $onLast = paginationXpath(paginationHtml(current: 223, last: 223));

    expect($onFirst->query('//a[@aria-label='.json_encode(__('pagination.first')).']')->length)->toBe(0)
        ->and($onFirst->query('//a[@aria-label='.json_encode(__('pagination.last')).']')->length)->toBe(1)
        ->and($onLast->query('//a[@aria-label='.json_encode(__('pagination.last')).']')->length)->toBe(0)
        ->and($onLast->query('//a[@aria-label='.json_encode(__('pagination.first')).']')->length)->toBe(1);
});

it('keeps the first page, the last page and the current page\'s neighbours in the window', function (): void {
    $xpath = paginationXpath(paginationHtml(current: 120, last: 223));
    $numbers = [];

    foreach ($xpath->query('//li[contains(@class, "sm:block")]//*[self::a or self::span][not(@class="sr-only")]') as $node) {
        $text = trim($node->textContent);

        if (ctype_digit($text)) {
            $numbers[] = (int) $text;
        }
    }

    $numbers = array_values(array_unique($numbers));

    expect($numbers)->toContain(1)
        ->toContain(119)
        ->toContain(120)
        ->toContain(121)
        ->toContain(223)
        ->and(count($numbers))->toBe(5);
});

it('carries one compact readout that names the page and the total for a screen reader', function (): void {
    $html = paginationHtml(current: 7, last: 223);

    expect($html)->toContain(e(__('pagination.position', ['current' => 7, 'last' => 223])))
        ->and($html)->toContain(e(__('pagination.position_label', ['current' => 7, 'last' => 223])));
});

it('keeps the crawlable previous and next links wherever they apply', function (): void {
    $first = paginationHtml(current: 1, last: 223);
    $middle = paginationHtml(current: 2, last: 223);
    $lastPage = paginationHtml(current: 223, last: 223);

    expect($first)->not->toContain('rel="prev"')
        ->and($first)->toContain('rel="next"')
        ->and($middle)->toContain('rel="prev"')
        ->and($middle)->toContain('rel="next"')
        ->and($lastPage)->toContain('rel="prev"')
        ->and($lastPage)->not->toContain('rel="next"');
});

it('marks the current page once in each rendering, never twice in the one a reader sees', function (): void {
    $xpath = paginationXpath(paginationHtml(current: 4, last: 10));

    $compact = $xpath->query('//li[contains(@class, "sm:hidden")]//*[@aria-current="page"]');
    $wide = $xpath->query('//li[contains(@class, "sm:block")]//*[@aria-current="page"]');
    $loose = $xpath->query('//*[@aria-current="page"][not(ancestor::li[contains(@class, "sm:hidden") or contains(@class, "sm:block")])]');

    expect($compact->length)->toBe(1)
        ->and($wide->length)->toBe(1)
        ->and($loose->length)->toBe(0);
});

it('prints the one page a gap would hide instead of an ellipsis that costs the same box', function (): void {
    $xpath = paginationXpath(paginationHtml(current: 4, last: 7));
    $numbers = [];

    foreach ($xpath->query('//li[contains(@class, "sm:block")]//*[self::a or self::span][not(@class="sr-only")]') as $node) {
        $text = trim($node->textContent);

        if (ctype_digit($text)) {
            $numbers[] = (int) $text;
        }
    }

    expect(array_values(array_unique($numbers)))->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($xpath->query('//li[contains(@class, "sm:block")]')->length)->toBeLessThanOrEqual(7)
        ->and(paginationHtml(current: 4, last: 7))->not->toContain('>...<');
});

it('still hides a gap of more than one page behind an ellipsis', function (): void {
    expect(paginationHtml(current: 5, last: 223))->toContain('>...<');
});

it('renders nothing at all for a single page', function (): void {
    expect(trim(paginationHtml(current: 1, last: 1)))->toBe('');
});

it('names every string it prints in all five locales', function (string $locale): void {
    foreach (['label', 'first', 'previous', 'next', 'last', 'page', 'position', 'position_label'] as $key) {
        expect(trans('pagination.'.$key, [], $locale))->not->toBe('pagination.'.$key);
    }
})->with(['uz', 'en', 'ru', 'de', 'es']);

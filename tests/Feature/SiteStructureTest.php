<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Symfony\Component\Finder\SplFileInfo;

const SITE_STRUCTURE_FROZEN = [
    'about/show',
    'billing/team-checkout',
    'blog/manage/categories/form',
    'blog/manage/categories/index',
    'blog/manage/form',
    'blog/manage/index',
    'blog/show',
    'dashboard/organization/billing',
    'dashboard/organization/members',
    'dashboard/organization/overview',
    'dashboard/organization/usage',
    'faq',
    'games/create',
    'games/create-limit',
    'games/edit',
    'games/grouping-create',
    'games/grouping-edit',
    'games/grouping-show',
    'games/jeopardy-create',
    'games/jeopardy-edit',
    'games/jeopardy-show',
    'games/match-pairs-create',
    'games/match-pairs-edit',
    'games/match-pairs-show',
    'games/online-quiz-questions',
    'games/online-quiz-reports',
    'games/online-quiz-subject-create',
    'games/online-quiz-subject-edit',
    'games/speed-reading-form',
    'games/tickets-create',
    'games/tickets-edit',
    'games/tickets-show',
    'home',
    'materials/crossword',
    'materials/math-crossword',
    'materials/presentation-create',
    'materials/topic',
    'materials/worksheet',
    'organizations/enquiry',
    'organizations/invite',
    'pricing/index',
    'videos/manage/form',
    'videos/manage/index',
    'videos/show',
];

function siteStructureSource(string $file): string
{
    return (string) preg_replace('/\{\{--.*?--\}\}|<!--.*?-->|<\?php.*?(\?>|\z)|(?<!@)@php\s.*?@endphp/s', '', (string) file_get_contents($file));
}

function siteStructureView(string $name): ?string
{
    return View::exists($name) ? View::getFinder()->find($name) : null;
}

/**
 * @return list<string>
 */
function siteStructureParts(string $source): array
{
    preg_match_all('/@(?:include|includeIf|component)\(\s*([\'"])([\w.:\/-]+)\1\s*[,)]/', $source, $included);
    preg_match_all('/<x-(?!slot\b|dynamic-component\b)([\w.:-]+)/', $source, $tags);

    return array_values(array_filter([
        ...array_map(siteStructureView(...), $included[2]),
        ...array_map(fn (string $tag): ?string => siteStructureView('components.'.$tag) ?? siteStructureView('components.'.$tag.'.index'), $tags[1]),
    ]));
}

/**
 * @param  array<string, true>  $seen
 */
function siteStructureStands(string $file, array $seen = []): bool
{
    if (isset($seen[$file])) {
        return false;
    }

    $source = siteStructureSource($file);

    if (preg_match('/\bclass\s*=\s*(["\'])(?:(?!\1).)*?(?<![\w-])dashboard-surface(?![\w-])/s', $source) === 1) {
        return true;
    }

    foreach (siteStructureParts($source) as $part) {
        if (siteStructureStands($part, [...$seen, $file => true])) {
            return true;
        }
    }

    return false;
}

/**
 * @return array<string, bool>
 */
function siteStructurePages(): array
{
    return collect(File::allFiles(resource_path('views/pages')))
        ->filter(fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.blade.php')
            && preg_match('/@extends\([^)]*[\'"]layouts\.app[\'"]/', siteStructureSource($file->getPathname())) === 1)
        ->mapWithKeys(fn (SplFileInfo $file): array => [
            substr($file->getRelativePathname(), 0, -strlen('.blade.php')) => siteStructureStands($file->getPathname()),
        ])
        ->sortKeys()
        ->all();
}

it('stands every page of the site in the shared surface', function (): void {
    $missing = array_keys(array_filter(siteStructurePages(), fn (bool $stands): bool => ! $stands));
    $new = array_values(array_diff($missing, SITE_STRUCTURE_FROZEN));

    expect($new)->toBe([], implode("\n", array_map(
        fn (string $page): string => 'resources/views/pages/'.$page.'.blade.php has no dashboard-surface: build the page from the shared parts of the site as docs/ai/design-system.md, "A new section", says.',
        $new,
    )));
});

it('keeps in the frozen list only the pages that still miss the surface', function (): void {
    $pages = siteStructurePages();
    $spare = array_values(array_filter(SITE_STRUCTURE_FROZEN, fn (string $page): bool => ($pages[$page] ?? true) === true));

    expect($spare)->toBe([], implode("\n", array_map(
        fn (string $page): string => 'resources/views/pages/'.$page.'.blade.php no longer needs its place: take it out of SITE_STRUCTURE_FROZEN, which can only become shorter (docs/ai/design-system.md, "A new section").',
        $spare,
    )))->and(SITE_STRUCTURE_FROZEN)->not->toContain('lessons/index')->not->toContain('lessons/show')
        ->and($pages['maths/index'] ?? null)->toBeTrue()
        ->and($pages['maths/topic'] ?? null)->toBeTrue();
});

it('follows a shared part into the next one and counts what cannot be resolved as missing', function (string $page, bool $stands): void {
    $root = sys_get_temp_dir().'/site-structure-'.bin2hex(random_bytes(6));
    File::makeDirectory($root.'/components/zz', 0755, true);
    File::put($root.'/zz-page.blade.php', $page);
    File::put($root.'/zz-part.blade.php', '<div><x-zz.shell title="a" /></div>');
    File::put($root.'/zz-loop.blade.php', "@include('zz-loop')");
    File::put($root.'/components/zz/shell.blade.php', '<section class="mt-3 dashboard-surface dashboard-surface--viewport">{{ $slot }}</section>');
    View::addLocation($root);

    try {
        expect(siteStructureStands($root.'/zz-page.blade.php'))->toBe($stands);
    } finally {
        File::deleteDirectory($root);
    }
})->with([
    'the surface itself' => ['<section class="dashboard-surface">', true],
    'a part of a part' => ["@include('zz-part', ['a' => 1])", true],
    'a component' => ['<x-zz.shell>text</x-zz.shell>', true],
    'the header alone' => ['<div class="dashboard-surface-header dashboard-surface--viewport">', false],
    'a comment' => ['{{-- <section class="dashboard-surface"> --}}', false],
    'a name made at run time' => ["@include('zz-'.\$name)", false],
    'a name from a variable' => ['@include($part)<x-dynamic-component :component="$part" />', false],
    'a view that is not there' => ["@include('zz-gone')", false],
    'a part that includes itself' => ["@include('zz-loop')", false],
]);

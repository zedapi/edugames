<?php

use App\Services\Blog\BlogContentSanitizer;

it('drops executable and embedded subtrees instead of leaking their contents', function (string $html): void {
    $output = app(BlogContentSanitizer::class)->sanitize($html);

    expect($output)->not->toContain('onerror')
        ->and($output)->not->toContain('onclick')
        ->and($output)->not->toContain('javascript:')
        ->and($output)->not->toContain('<script')
        ->and($output)->not->toContain('<iframe')
        ->and($output)->not->toContain('<style');
})->with([
    '<script>alert(1)</script>',
    '<style>body{display:none}</style>',
    '<iframe src="javascript:alert(1)"></iframe>',
    '<img src=x onerror=alert(1)>',
    '<a href="javascript:alert(1)">click</a>',
]);

it('re-inspects content hoisted out of a disallowed wrapper', function (string $html): void {
    $output = app(BlogContentSanitizer::class)->sanitize($html);

    expect($output)->not->toContain('onerror')
        ->and($output)->not->toContain('onclick')
        ->and($output)->not->toContain('javascript:')
        ->and($output)->not->toContain('<iframe');
})->with([
    '<section><img src=x onerror=alert(1)></section>',
    '<div><iframe src="javascript:alert(1)"></iframe></div>',
    '<figure><a href="javascript:alert(1)">click</a></figure>',
    '<div><div><div><img src=x onerror=alert(1)></div></div></div>',
    '<section><figure><a href="https://ok.example" onclick="alert(1)">t</a></figure></section>',
]);

it('keeps the allowed editorial markup intact', function (): void {
    $output = app(BlogContentSanitizer::class)->sanitize(
        '<p>keep <strong>bold</strong> and <a href="/uz/blog">link</a></p><ul><li>item</li></ul>'
    );

    expect($output)->toContain('<strong>bold</strong>')
        ->and($output)->toContain('<a href="/uz/blog">link</a>')
        ->and($output)->toContain('<li>item</li>');
});

it('forces external links to open safely', function (): void {
    $output = app(BlogContentSanitizer::class)->sanitize('<p><a href="https://example.com">x</a></p>');

    expect($output)->toContain('rel="noopener noreferrer"')
        ->and($output)->toContain('target="_blank"');
});

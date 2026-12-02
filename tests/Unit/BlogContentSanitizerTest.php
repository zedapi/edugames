<?php

use App\Services\Blog\BlogContentSanitizer;

it('fails closed to escaped plain text when the DOM sanitizer is unavailable', function (): void {
    $method = new ReflectionMethod(BlogContentSanitizer::class, 'sanitizeWithoutDom');
    $result = $method->invoke(
        new BlogContentSanitizer,
        '<a href="javascript:alert(1)" onclick="alert(2)">Open & view</a><script>alert(3)</script>',
    );

    expect($result)
        ->toBe('Open &amp; viewalert(3)')
        ->not->toContain('<a', 'javascript:', 'onclick', '<script');
});

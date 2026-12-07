<?php

use App\Support\LibrarySupport;

it('never advertises more than the request rail accepts', function (): void {
    // The live rails: public/.user.ini upload_max_filesize=10M, post_max_size=16M.
    expect(LibrarySupport::boundedPdfMaxKb(102336, 10 * 1024 * 1024, 16 * 1024 * 1024))->toBe(10240);
});

it('takes the smaller of the two request rails', function (): void {
    expect(LibrarySupport::boundedPdfMaxKb(102336, 16 * 1024 * 1024, 10 * 1024 * 1024))->toBe(10240);
});

it('keeps the library ceiling when it is the smaller one', function (): void {
    expect(LibrarySupport::boundedPdfMaxKb(8192, 10 * 1024 * 1024, 16 * 1024 * 1024))->toBe(8192);
});

it('falls back to the library ceiling when neither rail is readable', function (): void {
    expect(LibrarySupport::boundedPdfMaxKb(102336, 0, 0))->toBe(102336);
});

it('never returns zero', function (): void {
    expect(LibrarySupport::boundedPdfMaxKb(0, 512, 512))->toBe(1);
});

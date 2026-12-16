<?php

it('dumps colors for an out-of-band probe', function (): void {
    $html = $this->get('/uz/games/colors')->assertOk()->getContent();
    file_put_contents('/tmp/fg-page-colors.html', str_replace('http://localhost/', '/', $html));
    expect(true)->toBeTrue();
})->skip(fn () => ! env('FG_DUMP'), 'probe');

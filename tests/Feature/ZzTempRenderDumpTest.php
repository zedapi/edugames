<?php

it('dumps the free game pages for an out-of-band browser check', function (): void {
    foreach (['colors', 'mental-arithmetic'] as $game) {
        $html = $this->get('/uz/games/'.$game)->assertOk()->getContent();
        file_put_contents('/tmp/fg-page-'.$game.'.html', str_replace('http://localhost/', '/', $html));
    }

    expect(file_exists('/tmp/fg-page-colors.html'))->toBeTrue();
})->skip(fn () => ! env('FG_DUMP'), 'out-of-band probe');

<?php

it('renders the fullscreen layout when only the default csp nonce share is available', function () {
    config()->set('edugames.analytics.enabled', false);
    config()->set('edugames.recaptcha.enabled', false);

    $html = view('layouts.fullscreen-layout', [
        'title' => 'Fullscreen test',
    ])->render();

    expect($html)
        ->toContain('window.__EDUGAMES_SECURITY__')
        ->toContain('<!DOCTYPE html>')
        ->toContain('nonce=""');
});

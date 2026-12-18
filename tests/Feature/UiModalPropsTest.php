<?php

use Illuminate\Support\Facades\Blade;

it('renders the modal props its consumers pass', function (): void {
    $html = Blade::render('<x-ui.modal title-id="probe-title" description-id="probe-description" initial-focus="[data-probe-focus]"><p>body</p></x-ui.modal>');

    expect($html)->toContain("initialFocus: '[data-probe-focus]'")
        ->toContain('aria-labelledby="probe-title"')
        ->toContain('aria-describedby="probe-description"');
});

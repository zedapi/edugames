<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the room topbar as one action row with copy -> exit -> timer order', function (): void {
    $html = $this->get('/uz/games/online')
        ->assertOk()
        ->getContent();

    // The old wrapper markup must be gone entirely.
    expect($html)->not->toContain('room-topbar-meta');

    // Isolate the topbar markup: everything between the topbar container and the
    // scoreboard that follows it, so ordering is asserted on real DOM position.
    $start = strpos($html, 'id="roomTopbar"');
    $end = strpos($html, 'class="scoreboard"');
    expect($start)->not->toBeFalse();
    expect($end)->not->toBeFalse();
    expect($end)->toBeGreaterThan($start);

    $topbar = substr($html, $start, $end - $start);

    $copy = strpos($topbar, 'id="copyCodeBtn"');
    $leave = strpos($topbar, 'id="leaveBtn"');
    $timer = strpos($topbar, 'id="timeValue"');

    expect($copy)->not->toBeFalse();
    expect($leave)->not->toBeFalse();
    expect($timer)->not->toBeFalse();

    // copy -> exit -> timer, in real DOM order.
    expect($copy)->toBeLessThan($leave);
    expect($leave)->toBeLessThan($timer);

    // The status pill must survive the move and stay inside the topbar.
    expect(strpos($topbar, 'id="stateValue"'))->not->toBeFalse();
});

it('renders the leave button and timer exactly once each', function (): void {
    $html = $this->get('/uz/games/online')
        ->assertOk()
        ->getContent();

    // No duplicate rendering anywhere on the page.
    expect(substr_count($html, 'id="leaveBtn"'))->toBe(1);
    expect(substr_count($html, 'id="timeValue"'))->toBe(1);
});

it('announces the room dialog messages to assistive technology', function (): void {
    $this->get('/uz/games/online')
        ->assertOk()
        ->assertSee('<div class="alert-box" id="joinAlertBox" role="alert" hidden></div>', false)
        ->assertSee('<div class="alert-box" id="alertBox" role="alert" hidden></div>', false);
});

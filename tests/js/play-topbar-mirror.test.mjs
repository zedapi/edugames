import assert from 'node:assert/strict';
import { test } from 'node:test';

import { expandPlayTopbar } from '../browser/support/play-topbar.mjs';

const expand = (source) => expandPlayTopbar(source, (key) => `t:${key}`);

test('keeps the linked brand and the h1 of a play bar with brand-href and heading', () => {
    const html = expand(`<x-games.play-topbar id="oqPageHeader" :brand-href="route('hub', ['locale' => $locale])" :heading="$set->title" tone="dark"><x-slot:start>S</x-slot:start><x-slot:end>E</x-slot:end></x-games.play-topbar>`);

    assert.match(html, /^<header class="game-play-topbar game-play-topbar--dark" id="oqPageHeader">/);
    assert.match(html, /<h1 class="sr-only">Harness set<\/h1>/);
    assert.match(html, /<a href="\/" class="game-play-topbar__brand" aria-label="EduGames.uz">/);
    assert.match(html, /<div class="game-play-topbar__start">S<\/div>/);
    assert.match(html, /<div class="game-play-topbar__end">E<\/div>/);
});

test('renders the brand as a hidden span and drops the h1 without brand-href or heading', () => {
    const html = expand('<x-games.play-topbar><x-slot:start>S</x-slot:start></x-games.play-topbar>');

    assert.match(html, /<span class="game-play-topbar__brand" aria-hidden="true">/);
    assert.doesNotMatch(html, /<a href=|<h1/);
});

test('passes static attributes through on a pill and leaves component props out', () => {
    const html = expand(`<x-games.play-topbar-pill id="ticketsRevealDialogTitle" class="ma-stat" tone="success" icon="tag" :label="__('tickets.play.ticket_label')"><strong>1</strong></x-games.play-topbar-pill>`);

    assert.match(html, /^<span class="game-play-topbar__pill game-play-topbar__pill--success ma-stat" id="ticketsRevealDialogTitle" title="t:tickets\.play\.ticket_label">/);
    assert.match(html, /<x-menu\.icon name="tag" aria-hidden="true" \/>/);
    assert.doesNotMatch(html, /\btone=|\bicon="tag" title|:label=/);
});

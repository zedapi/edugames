import { startDeck } from './deck.js';
import { drawScenes } from './scenes/place.js';
import { loadTools } from './scenes/tools/load.js';

const deck = document.querySelector('[data-lesson-deck]');

document.querySelectorAll('.ls-pic > img').forEach((picture) => {
    picture.addEventListener('error', () => picture.classList.add('ls-missing'));
    picture.addEventListener('load', () => picture.classList.remove('ls-missing'));
});

drawScenes(document);

const hosts = deck?.querySelectorAll('[data-live]') ?? [];

if (hosts.length > 0) {
    const { classList } = document.documentElement;
    classList.add('lesson-starting');
    Promise.all([import('./live.js'), loadTools(hosts)]).then(([{ startLive }, tools]) => startLive(tools), (error) => window.reportError?.(error)).then((startLive) => queueMicrotask(() => {
        classList.remove('lesson-starting');
        startDeck(deck, startLive);
    }));
} else if (deck) {
    startDeck(deck);
}

import { startDeck } from './deck.js';
import { drawScenes } from './scenes/place.js';

const deck = document.querySelector('[data-lesson-deck]');

document.querySelectorAll('.ls-pic > img').forEach((picture) => {
    picture.addEventListener('error', () => picture.classList.add('ls-missing'));
    picture.addEventListener('load', () => picture.classList.remove('ls-missing'));
});

drawScenes(document);

if (deck) {
    startDeck(deck);
}

import { startCardTurns } from './lib/card-turn.js';
import { countHeroPresses } from './lib/hero-presses.js';

const hero = document.querySelector('[data-home-hero]');

if (hero) {
    startCardTurns(hero);
    countHeroPresses(hero);
}

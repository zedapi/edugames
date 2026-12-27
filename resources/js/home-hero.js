import { startCardTurns } from './lib/card-turn.js';
import { countHeroPresses } from './lib/hero-presses.js';
import { startHomeSound } from './lib/home-sound.js';
import { startSeasonPlay } from './lib/season-play.js';

const hero = document.querySelector('[data-home-hero]');

if (hero) {
    startCardTurns(hero);
    countHeroPresses(hero);

    if (hero.classList.contains('home-hero--season')) {
        startSeasonPlay(hero);
    }
}

const sound = document.querySelector('[data-home-sound]');

if (sound) {
    startHomeSound(sound);
}

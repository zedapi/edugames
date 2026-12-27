import { sendEvents } from './home-cards-events.js';

const LEAST_QUERY_LENGTH = 2;
const QUIET_MS = 2000;
const MOST_EVENTS = 20;
const STAYING = new Set(['arrow', 'pause']);

export function countHeroPresses(hero) {
    const url = hero.dataset.heroCount;
    const field = hero.querySelector('[role="combobox"]');

    if (!url) {
        return;
    }

    let waiting = [];
    let quiet = null;

    function send() {
        clearTimeout(quiet);

        const events = waiting;

        waiting = [];

        for (let first = 0; first < events.length; first += MOST_EVENTS) {
            sendEvents(url, null, events.slice(first, first + MOST_EVENTS));
        }
    }

    function count(item) {
        waiting.push({ event: 'hero_pressed', item });

        if (!STAYING.has(item) || waiting.length === MOST_EVENTS) {
            send();

            return;
        }

        clearTimeout(quiet);
        quiet = setTimeout(send, QUIET_MS);
    }

    const hasQuery = () => field.value.trim().length >= LEAST_QUERY_LENGTH;

    document.addEventListener('visibilitychange', () => document.hidden && send());
    window.addEventListener('pagehide', send);

    hero.addEventListener('click', ({ defaultPrevented, target }) => {
        const pressed = target.closest('[data-hero-item]');

        if (pressed && !defaultPrevented) {
            count(pressed.dataset.heroItem);
        }
    });

    hero.addEventListener('click', ({ target }) => {
        const isAnswer = target.closest('.header-global-search__panel a') !== null;

        if (isAnswer || (target.closest('.header-global-search__submit') && hasQuery())) {
            count('search');
        }
    }, { capture: true });

    field?.addEventListener('keydown', ({ key, repeat }) => {
        if (key === 'Enter' && !repeat && (hasQuery() || field.getAttribute('aria-activedescendant'))) {
            count('search');
        }
    }, { capture: true });
}

import { expect } from '@playwright/test';
import { audit } from './online-tug-fit.mjs';
import { openMatch, QUESTIONS } from './online-tug-match.mjs';

export const KINDS = Object.keys(QUESTIONS);

export const NOTICES = {
    paused: () => window.stage.pause(),
    paused_both: () => window.stage.pause(38_000, true),
    offline: () => window.stage.connection('reconnecting'),
    updating: () => window.stage.connection('updating'),
    replaced: () => window.stage.connection('replaced'),
    session_ended: () => window.stage.connection('session_ended'),
    finished: () => window.stage.finished(),
    next: () => window.stage.unanswered(),
    countdown: () => window.stage.countdown('start', 60_000),
    resume: () => window.stage.countdown('resume', 60_000),
    tiebreak: () => {
        window.stage.play();
        window.stage.tiebreak();
    },
};

const TITLES = {
    paused: 'paused', paused_both: 'paused_both', offline: 'reconnecting', updating: 'updating', replaced: 'replaced', session_ended: 'session_ended',
    finished: 'finished', next: 'next', countdown: 'team_host', resume: 'resumes', tiebreak: 'tiebreak',
};

export const dimensions = (size) => size.split('x').map(Number);
export const sideways = (size) => {
    const [width, height] = dimensions(size);

    return width >= 480 && height <= 500 && width / height >= 7 / 5;
};

export const check = async (page, size, place, options = {}) => {
    const seen = await audit(page, { short: sideways(size), ...options });

    expect.soft(seen.faults, `${size} ${place}`).toEqual([]);

    return seen;
};

export const score = (page, host, guest) => page.evaluate((points) => window.stage.score(...points), [host, guest]);

export const online = (page) => page.evaluate(() => window.stage.back());

export const titled = (page, name) => page.evaluate((key) => {
    const title = document.querySelector('[data-notice-title]');

    return title.checkVisibility() && title.textContent === window.game.text(`screens.match.${key}`, { name: window.game.state().players.guest.name });
}, TITLES[name]);

export const open = async (page, size, options = {}) => {
    const [width, height] = dimensions(size);

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.setViewportSize({ width, height });

    const errors = await openMatch(page, options);

    await page.evaluate(() => document.fonts.load('600 1em Onest'));

    return errors;
};

export const wrong = async (page, right) => {
    await page.evaluate((index) => window.stage.answer(index === 0 ? 1 : 0, index), right);
};

export const measured = async (page, size, prepare) => {
    await prepare(page);

    return (await audit(page, { short: sideways(size) })).places;
};

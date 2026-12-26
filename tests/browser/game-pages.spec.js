import { test, expect } from '@playwright/test';
import { gamePages, openGame } from './support/game-pages.mjs';

const GAMES = ['true-false', 'jeopardy', 'match-pairs', 'grouping', 'odd-one-out', 'tickets', 'tug-of-war', 'baraban', 'colors', 'memory', 'flags', 'mental-arithmetic', 'speed-reading', 'online', 'online-quiz'];

const ANSWERS = {
    'tug-of-war': {
        '/questions': [{ question: 'QA-PROMPT-01', options: ['QA-CORRECT-01', 'QA-WRONG-01'], h: 'harness' }],
    },
    baraban: {
        '/questions': {
            success: true,
            answer_salt: 'harness',
            questions: [{ id: 'harness-1', type: 'single_choice', question: 'QA-PROMPT-01', options: ['QA-CORRECT-01', 'QA-WRONG-01'], grade_token: 'harness' }],
            total: 1,
            title: 'Harness',
        },
    },
    online: {
        '/api/free-games/bad-words': [],
    },
};

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const game of GAMES) {
    test(`${game} opens on a phone without page errors`, async ({ page }) => {
        const { requests, errors } = await openGame(page, { game, answer: { '/plays': { ok: true }, ...ANSWERS[game] } });

        await page.waitForTimeout(500);

        expect(errors).toEqual([]);
        expect(requests.filter((request) => !request.expected)).toEqual([]);
    });
}

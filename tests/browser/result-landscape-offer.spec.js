import { test } from '@playwright/test';
import { winnersUncovered } from './support/result-landscape.mjs';

for (const [width, height] of [[800, 360], [870, 345], [877, 411], [896, 360], [915, 363], [932, 350]]) {
    test.describe(`tug of war on a phone held sideways, ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            test(`leaves the winners uncovered between the score and the buttons${notice ? ', with the cookie notice unanswered' : ''}`, ({ page }) => winnersUncovered(page, width, height, notice));
        }
    });
}

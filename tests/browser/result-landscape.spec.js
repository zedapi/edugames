import { test } from '@playwright/test';
import { winnersUncovered } from './support/result-landscape.mjs';

for (const [width, height] of [[568, 320], [640, 360], [667, 375], [734, 343], [740, 360], [812, 375], [844, 390], [878, 412], [932, 430]]) {
    test.describe(`tug of war on a phone held sideways, ${width}x${height}`, () => {
        test.use({ viewport: { width, height }, hasTouch: true, isMobile: true });

        for (const notice of [false, true]) {
            test(`leaves the winners uncovered between the score and the buttons${notice ? ', with the cookie notice unanswered' : ''}`, ({ page }) => winnersUncovered(page, width, height, notice));
        }
    });
}

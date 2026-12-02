import { expect, test } from '@playwright/test';

// REG-01 placeholder from `tasks.md` / `online-tug-of-war-public-rooms` §8 — expanded here.
// Full two-browser flows (create + join, list updates, filled-room delist) need
// GAME_ONLINE_PUBLIC_ROOMS_ENABLED=true, realtime, and signed-in contexts — see brief
// `tasks/online-tug-of-war-public-rooms/08-rollout-and-testing.md`.

const LOBBY_URL = '/uz/games/online';

test('public rooms block is absent when the feature flag is off', async ({ page }) => {
    await page.goto(LOBBY_URL, { waitUntil: 'domcontentloaded' });
    await page.locator('#lobbyShell').waitFor();

    await expect(page.locator('#publicRoomsSection')).toHaveCount(0);
});

import { gzipSync } from 'node:zlib';
import { expect, test } from '@playwright/test';
import { gamePages } from './support/game-pages.mjs';
import { STATE, gateMarkup } from './support/guest-gate-markup.mjs';
import { awaitResult, openFreeGame, startRound, tapFlag } from './support/free-game-round.mjs';

const SIZES = [[320, 568], [360, 640], [390, 664], [390, 844], [568, 320], [740, 360], [844, 390], [820, 1180], [1366, 641], [1504, 725], [1920, 953]];
const PICTURES = /\/world-[0-9a-f]{7}\/[a-z]{2}\.svg$/;
const COUNT_KEY = 'edugames:free-games:flags:count';
const OPTION = '.flag-option';
const STRIP = ['uz', 'jp', 'br', 'ke', 'ca'];
const roundsAsked = (requests) => requests.filter(({ path }) => path.endsWith('/rounds'));

const withDataset = (arrange) => (html) => html.replace(/dataset: (\[.*?\]),\n/s, (whole, json) => `dataset: ${JSON.stringify(arrange(JSON.parse(json)))},\n`);
const longestFirst = withDataset((flags) => [...flags].sort((one, other) => other.name.length - one.name.length));
const only = (codes, count) => (html) => withDataset((flags) => codes.map((code) => flags.find((flag) => flag.code === code)))(html)
    .replace('questionCounts: [20,', `questionCounts: [${count},`)
    .replace('name="flags-count" value="20"', `name="flags-count" value="${count}"`);

const open = async (page, options = {}) => {
    await page.addInitScript(() => {
        Element.prototype.requestFullscreen = () => Promise.reject(new Error('windowed'));
    });
    const game = await openFreeGame(page, { game: 'flags', size: [1366, 641], ...options });
    await page.locator('#ready-btn').waitFor();
    await expect(page.locator('[x-show="loaded"]')).toBeHidden();

    return game;
};

const keepOrder = (page) => page.evaluate(() => {
    Math.random = () => 0.999999;
});

const stopClock = async (page) => page.clock.pauseAt(await page.evaluate(() => Date.now() + 500));

const open4 = async (page) => {
    for (let step = 0; step < 100; step += 1) {
        if (await page.locator(`${OPTION}:enabled`).count() === 4) {
            return;
        }

        await page.clock.runFor(20);
        await page.waitForTimeout(10);
    }

    throw new Error('the answers never opened');
};

const nextFlag = async (page) => {
    await page.waitForFunction(() => document.getElementById('flags-picture').dataset.state === 'shown');
    await open4(page);
};

const eachSize = async (page, check) => {
    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await expect.poll(check, { message: `${width}x${height}` }).toEqual([]);
    }
};

const stageProblems = (page) => page.evaluate(() => {
    const problems = [];
    const box = (node) => node.getBoundingClientRect();
    const crosses = (one, other) => one.left < other.right && one.right > other.left && one.top < other.bottom && one.bottom > other.top;
    const shell = document.querySelector('.free-game-shell');
    const area = box(shell);
    const whole = ({ left, top, right, bottom }) => left >= area.left && top >= area.top && right <= area.right && bottom <= Math.min(area.bottom, innerHeight);
    const controls = [...document.querySelectorAll('.view-home-btn, .view-settings-btn')].map(box);
    const options = [...document.querySelectorAll('.flag-option')];
    const image = document.getElementById('flag-image');
    const parts = { line: '#flags-line', time: '#timer-text', image: '#flag-image' };

    Object.entries(parts).forEach(([name, selector]) => {
        const found = box(document.querySelector(selector));

        if (! whole(found) || controls.some((control) => crosses(control, found))) {
            problems.push(`${name} is cut or covered`);
        }
    });

    if (options.length !== 4) {
        problems.push(`${options.length} answers`);
    }

    options.forEach((option) => {
        const name = option.querySelector('.flag-option__name');
        const outer = box(option);
        const inner = box(name);
        const lines = Math.round(inner.height / parseFloat(getComputedStyle(name).lineHeight));
        const reached = [[outer.left + 12, outer.top + 4], [outer.right - 12, outer.bottom - 4]].every(([x, y]) => {
            const top = document.elementFromPoint(x, y);

            return option.contains(top) || (option.disabled && top?.contains(option));
        });

        if (! whole(outer) || ! reached || controls.some((control) => crosses(control, outer))) {
            problems.push(`${name.textContent} is cut or covered`);
        }

        if (outer.height < 44 || parseFloat(getComputedStyle(name).fontSize) < 16) {
            problems.push(`${name.textContent} is small`);
        }

        if (name.scrollWidth > name.clientWidth + 1 || inner.right > outer.right || inner.top < outer.top || inner.bottom > outer.bottom || lines > 2) {
            problems.push(`${name.textContent} leaves its button`);
        }
    });

    if (Math.abs(box(image).width / box(image).height - image.naturalWidth / image.naturalHeight) > 0.03) {
        problems.push('the flag lost its shape');
    }

    [document.scrollingElement, shell, document.getElementById('game-screen')].forEach((node) => {
        node.scrollTo(200, 200);

        if (node.scrollTop > 1 || node.scrollLeft > 1) {
            problems.push(`${node.id || node.tagName} scrolls`);
        }

        node.scrollTo(0, 0);
    });

    return problems;
});

const setupProblems = (page) => page.evaluate(() => {
    const problems = [];
    const start = document.getElementById('ready-btn').getBoundingClientRect();
    const scroller = document.querySelector('#flags-setup [data-setup-scroll]');
    const view = scroller.getBoundingClientRect();
    const notice = document.getElementById('cookieConsentBanner').getBoundingClientRect();
    const covered = [...document.querySelectorAll('.view-home-btn, .view-settings-btn')].map((node) => node.getBoundingClientRect())
        .some((control) => control.right > start.left && control.left < start.right && control.bottom > start.top && control.top < start.bottom);

    if (covered || start.bottom > innerHeight || start.right > innerWidth || (notice.height && start.bottom > notice.top) || start.height < 44) {
        problems.push('the start button is cut or covered');
    }

    document.querySelectorAll('.flags-count').forEach((option) => {
        const outer = option.getBoundingClientRect();
        const chosen = option.querySelector('input').checked;

        [...option.querySelectorAll('span')].forEach((text) => {
            const range = document.createRange();
            range.selectNodeContents(text);
            const { left, right } = range.getBoundingClientRect();

            if (left < outer.left || right > outer.right || parseFloat(getComputedStyle(text).fontSize) < 16) {
                problems.push(`${text.textContent} leaves its option`);
            }
        });

        if ((! notice.height || chosen) && (outer.top < view.top - 1 || outer.bottom > view.bottom + 1)) {
            problems.push(`${option.textContent.trim().slice(0, 3)} is out of sight`);
        }
    });

    return problems;
});

test.beforeAll(() => {
    test.setTimeout(150_000);
    gamePages();
});

for (const locale of ['uz', 'ru', 'de']) {
    for (const consent of ['accepted', 'none']) {
        test(`${locale}: every part of the flags game is whole at each size, the notice ${consent === 'none' ? 'unanswered' : 'answered'}`, async ({ page }) => {
            const { errors } = await open(page, { locale, consent, edit: longestFirst });
            const notice = page.locator('#cookieConsentBanner');

            await expect(notice).toBeVisible({ visible: consent === 'none' });
            await eachSize(page, () => setupProblems(page));
            await keepOrder(page);
            await startRound(page);
            await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
            await expect(notice).toBeHidden();
            await stopClock(page);
            await eachSize(page, () => stageProblems(page));
            await tapFlag(page, false);
            await eachSize(page, () => stageProblems(page));
            expect(await page.evaluate(() => localStorage.getItem('edugames:cookie-consent') === null)).toBe(consent === 'none');
            expect(errors).toEqual([]);
        });
    }
}

test('the cookie notice comes back with the end window and the setup', async ({ page }) => {
    await open(page, { consent: 'none', edit: only(['uz', 'jp', 'qa', 'br'], 4) });
    const place = () => page.locator('#cookieConsentBanner').getAttribute('data-place');
    await startRound(page);
    expect(await place()).toBe('away');

    for (let question = 0; question < 4; question += 1) {
        await tapFlag(page, true);
        await page.clock.fastForward(1000);
    }

    await awaitResult(page);
    expect(await place()).not.toBe('away');
    await page.locator('#flags-view-settings').click();
    await page.locator('#flags-setup-btn').click();
    await expect(page.locator('#cookieConsentBanner')).toBeVisible();
});

const dimmed = (page) => page.locator(OPTION).evaluateAll((options) => options.filter((option) => getComputedStyle(option).opacity < 0.6).length);

test('the clock waits for a flag that is five seconds late', async ({ page }) => {
    await open(page);
    let release;
    const held = new Promise((resolve) => {
        release = resolve;
    });
    await page.route(PICTURES, async (route) => {
        await held;
        await route.fallback();
    });
    await stopClock(page);
    await startRound(page);
    await page.clock.runFor(5000);
    await expect(page.locator(`${OPTION}:disabled`)).toHaveCount(4);
    await expect(page.locator('#flags-picture')).toHaveAttribute('data-state', 'waiting');
    await expect(page.locator('#flag-options')).toHaveAttribute('aria-busy', 'true');
    await expect.poll(() => dimmed(page)).toBe(4);
    await expect(page.locator('#timer-text')).toHaveText('7');

    release();
    await page.waitForFunction(() => document.getElementById('flags-picture').dataset.state === 'shown');
    await open4(page);
    await expect(page.locator('#flag-options')).not.toHaveAttribute('aria-busy');
    expect(await dimmed(page)).toBe(0);
    await expect(page.locator('#timer-text')).toHaveText('7');
    await expect(page.locator('#q-number')).toHaveText('1 / 20');
    await page.clock.runFor(1100);
    await expect(page.locator('#timer-text')).toHaveText('6');
});

test('a flag that is nine seconds late costs no question', async ({ page }) => {
    await open(page, { edit: withDataset((flags) => flags) });
    await keepOrder(page);
    const requested = [];
    await page.route(PICTURES, async (route) => {
        requested.push(route.request().url());

        if (requested.length === 1) {
            return;
        }

        await route.fallback();
    });
    await stopClock(page);
    await startRound(page);
    const first = await page.locator('#flag-image').getAttribute('src');
    await page.clock.runFor(7700);
    expect(await page.locator('#flag-image').getAttribute('src')).toBe(first);
    await page.clock.runFor(500);
    expect(await page.locator('#flag-image').getAttribute('src')).not.toBe(first);
    await page.waitForFunction(() => document.getElementById('flags-picture').dataset.state === 'shown');
    await open4(page);
    await page.clock.runFor(800);
    await expect(page.locator('#q-number')).toHaveText('1 / 20');
    await tapFlag(page, true);
    await expect(page.locator('#correct-val')).toHaveText('1');
});

test('the wait stands still while the tab is hidden', async ({ page }) => {
    await open(page);
    await page.route(PICTURES, () => {});
    await stopClock(page);
    await startRound(page);
    const first = await page.locator('#flag-image').getAttribute('src');
    const hide = (hidden) => page.evaluate((value) => Object.defineProperty(document, 'hidden', { configurable: true, value }), hidden);
    await page.clock.runFor(4000);
    await hide(true);
    await page.clock.runFor(30_000);
    expect(await page.locator('#flag-image').getAttribute('src')).toBe(first);
    await hide(false);
    await page.clock.runFor(3700);
    expect(await page.locator('#flag-image').getAttribute('src')).toBe(first);
    await page.clock.runFor(400);
    expect(await page.locator('#flag-image').getAttribute('src')).not.toBe(first);
});

test('three flags in a row that do not come stop the round, and nothing is sent', async ({ page }) => {
    const { requests, errors } = await open(page, { locale: 'ru' });
    await page.route(PICTURES, (route) => route.abort());
    await startRound(page);

    await expect(page.locator('#flags-stopped')).toBeVisible();
    await expect(page.locator('#flags-stopped-text')).toHaveText('Флаги не загрузились. Проверьте интернет и начните заново.');
    await expect(page.locator('#flags-play')).toBeHidden();
    await expect(page.locator('#flags-stopped-restart')).toBeFocused();
    const ring = () => page.locator('#flags-stopped-restart').evaluate((button) => {
        const probe = document.createElement('i');
        document.body.append(probe);
        const colour = (token) => {
            probe.style.color = `var(${token})`;

            return getComputedStyle(probe).color;
        };
        const tones = { light: colour('--color-brand-500'), dark: colour('--color-brand-300') };
        const shown = getComputedStyle(button).outlineColor;
        probe.remove();

        return Object.keys(tones).find((theme) => tones[theme] === shown);
    });
    await page.keyboard.press('Shift');
    expect(await ring()).toBe('light');
    await page.evaluate(() => document.documentElement.classList.add('dark'));
    expect(await ring()).toBe('dark');
    await page.clock.fastForward(20_000);
    await expect(page.locator('#resultWindow')).toBeHidden();
    expect(requests.filter(({ method, path }) => method === 'POST' && /\/(rankings|progress)$/.test(path))).toEqual([]);

    await page.unroute(PICTURES);
    await page.locator('#flags-stopped-restart').click();
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await expect(page.locator('#q-number')).toHaveText('1 / 20');
    expect(requests.filter(({ path }) => path.endsWith('/rounds'))).toHaveLength(2);
    expect(errors).toEqual([]);
});

test('a stopped round leaves nothing running, sends no result and is spent for a guest', async ({ page }) => {
    const spent = { ...STATE, variant: 'soft', used: 1, remaining: 2, blocked: false, show_modal: true };
    const ready = gateMarkup({ ...STATE, variant: 'soft', used: 0, remaining: 3, blocked: false, show_modal: false });
    const { requests } = await open(page, {
        answer: { '/rounds': { ok: true, round_token: 'round', guest_gate: spent } },
        edit: (html) => html.replace('</body>', () => `${ready}</body>`),
    });
    await page.evaluate(() => {
        window.__timers = new Set();
        window.__started = 0;
        const { setInterval, clearInterval } = window;
        window.setInterval = (...rest) => {
            const id = setInterval(...rest);
            window.__timers.add(id);
            window.__started += 1;

            return id;
        };
        window.clearInterval = (id) => {
            window.__timers.delete(id);
            clearInterval(id);
        };
    });
    const timers = () => page.evaluate(() => window.__timers.size);
    const gate = page.locator('[data-guest-gate-dialog]');
    let first = null;
    let asked = 0;
    await page.route(PICTURES, (route) => {
        first ??= route.request().url();
        asked += 1;

        return route.request().url() === first ? route.fallback() : route.abort();
    });

    await startRound(page);
    await tapFlag(page, true);
    await expect(gate).toBeHidden();
    expect(await page.evaluate(() => window.__started)).toBeGreaterThan(1);
    await page.clock.fastForward(1000);
    await expect(page.locator('#flags-stopped')).toBeVisible();
    await expect(gate).toBeVisible();
    expect(await timers()).toBe(0);

    const askedAtStop = asked;
    await page.clock.runFor(20_000);
    expect(asked).toBe(askedAtStop);
    await expect(page.locator('#resultWindow')).toBeHidden();
    expect(requests.filter(({ method }) => method === 'POST').map(({ path }) => path.split('/').at(-1))).toEqual(['rounds', 'progress']);
});

test('every right answer reports the progress of its round before the result', async ({ page }) => {
    const { requests } = await open(page, { edit: only(['uz', 'jp', 'qa', 'br'], 4) });
    await startRound(page);

    for (const right of [true, false, true, true]) {
        await tapFlag(page, right);
        await page.clock.fastForward(1600);
    }

    await awaitResult(page);
    const sent = () => requests.filter(({ method, path }) => method === 'POST' && /\/(progress|rankings)$/.test(path));
    await expect.poll(() => sent().map(({ path }) => path.split('/').at(-1))).toEqual(['progress', 'progress', 'progress', 'rankings']);
    expect(sent().slice(0, 3).map(({ body }) => JSON.parse(body))).toEqual([1, 2, 3].map((score) => ({ round_token: 'round', score })));
});

test('a flag that fails twice in a round with no other left counts as not answered', async ({ page }) => {
    const { requests } = await open(page, { edit: only(['uz', 'jp', 'qa', 'br'], 4) });
    const asked = [];
    await page.route(/\/jp\.svg$/, (route) => {
        asked.push(route.request().url());

        return route.abort();
    });
    await startRound(page);

    for (let question = 0; question < 3; question += 1) {
        await tapFlag(page, true);
        await page.clock.fastForward(1000);
    }

    await awaitResult(page);
    await expect(page.locator('#resultWindow [data-result-score]')).toHaveText('3/4');
    expect(asked.length).toBeGreaterThanOrEqual(2);
    const sent = requests.find(({ method, path }) => method === 'POST' && path.endsWith('/rankings')).body;
    expect(sent).toMatch(/score\D+3\b/);
    expect(sent).toMatch(/level\D+4\b/);
});

test('the start of a round fetches the flags of three questions at most', async ({ page }) => {
    const fetched = [];
    await open(page, { edit: withDataset((flags) => flags.filter(({ code }) => ! STRIP.includes(code))) });
    page.on('request', (request) => PICTURES.test(request.url()) && fetched.push(request.url()));
    await startRound(page);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await page.waitForTimeout(300);
    expect(new Set(fetched).size).toBe(3);
    expect(fetched.every((address) => new URL(address).origin === new URL(page.url()).origin)).toBe(true);
});

const answerIndex = (page, right) => page.evaluate((wanted) => {
    const shown = document.getElementById('flag-image').getAttribute('src');
    const { code } = window.__FREE_GAME_CONFIG__.dataset.find(({ image }) => image === shown);

    return [...document.querySelectorAll('.flag-option')].findIndex((option) => (option.dataset.optionCode === code) === wanted);
}, right);

test('the keys 1 to 4 answer once, and nothing else does', async ({ page }) => {
    await open(page);
    await startRound(page);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await stopClock(page);
    const answered = () => page.locator('#flag-options').getAttribute('data-state');
    const right = `${await answerIndex(page, true) + 1}`;

    for (const key of ['5', '0', 'a', 'Enter', `Control+${right}`, `Alt+${right}`, `Meta+${right}`]) {
        await page.keyboard.press(key);
        expect(await answered(), key).toBe('open');
    }

    await page.evaluate((key) => document.body.dispatchEvent(new KeyboardEvent('keydown', { key, repeat: true, bubbles: true })), right);
    expect(await answered(), 'a held key').toBe('open');

    await page.locator('#flags-view-settings').click();
    await page.clock.runFor(100);
    await page.keyboard.press(right);
    expect(await answered(), 'the settings card').toBe('open');
    await page.locator('#flags-leaderboard-btn').click();
    await page.keyboard.press(right);
    expect(await answered(), 'a window').toBe('open');
    await page.keyboard.press('Escape');

    await page.evaluate(() => document.body.classList.add('guest-gate-open'));
    await page.keyboard.press(right);
    expect(await answered(), 'the sign-up gate').toBe('open');
    await page.evaluate(() => document.body.classList.remove('guest-gate-open'));

    await page.keyboard.press(right);
    expect(await answered()).toBe('revealed');
    await expect(page.locator('#correct-val')).toHaveText('1');
    await page.keyboard.press(right);
    await page.clock.runFor(500);
    await expect(page.locator('#correct-val')).toHaveText('1');
    await expect(page.locator('#q-number')).toHaveText('1 / 20');
});

test('a right answer stays 900 ms, a wrong one 1600 ms unless a tap or a key moves on after 900', async ({ page }) => {
    await open(page);
    await startRound(page);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await stopClock(page);
    const number = page.locator('#q-number');
    const next = async (text) => {
        await expect(number).toHaveText(text);
        await nextFlag(page);
    };

    await tapFlag(page, true);
    await page.clock.runFor(880);
    await expect(number).toHaveText('1 / 20');
    await page.clock.runFor(30);
    await next('2 / 20');

    await tapFlag(page, false);
    await page.clock.runFor(1580);
    await expect(number).toHaveText('2 / 20');
    await page.clock.runFor(30);
    await next('3 / 20');

    await tapFlag(page, false);
    await page.clock.runFor(850);
    await page.locator('#flag-options').click();
    await page.keyboard.press('Enter');
    await expect(number, 'too early').toHaveText('3 / 20');
    await page.clock.runFor(60);
    await page.locator('#flags-ask').click();
    await next('4 / 20');

    await tapFlag(page, false);
    await page.clock.runFor(910);
    await page.keyboard.press('Enter');
    await next('5 / 20');
});

test('a question out of time ends the streak, and it and a mistake mark the right answer', async ({ page }) => {
    await open(page);
    await startRound(page);
    await stopClock(page);
    const streak = page.locator('#streak-val');
    const marks = async (kind) => page.locator(`.flag-option__${kind}`).evaluateAll((icons) => icons.flatMap((icon, index) => (icon.checkVisibility() ? [index] : [])));

    for (let question = 0; question < 2; question += 1) {
        await nextFlag(page);
        await tapFlag(page, true);
        await page.clock.runFor(910);
    }

    await nextFlag(page);
    await expect(streak).toHaveText('2');
    await expect(streak).toBeVisible();
    const late = await answerIndex(page, true);
    await page.clock.runFor(7100);
    await expect(page.locator('#flag-options')).toHaveAttribute('data-state', 'revealed');
    expect([await marks('right'), await marks('wrong')]).toEqual([[late], []]);
    await expect(streak).toHaveText('0');
    await expect(streak).toBeHidden();

    await page.clock.runFor(1610);
    await nextFlag(page);
    const [right, wrong] = [await answerIndex(page, true), await answerIndex(page, false)];
    await tapFlag(page, false);
    expect([await marks('right'), await marks('wrong')]).toEqual([[right], [wrong]]);
});

test('a drawn flag ends the row of failures', async ({ page }) => {
    await open(page, { edit: only(['uz', 'jp', 'qa', 'br', 'ke', 'ca'], 4) });
    await keepOrder(page);
    await page.route(/\/(uz|jp|br)\.svg$/, (route) => route.abort());
    await startRound(page);
    await tapFlag(page, true);
    await page.clock.fastForward(1000);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await expect(page.locator('#flag-image')).toHaveAttribute('src', /\/ke\.svg$/);
    await expect(page.locator('#q-number')).toHaveText('2 / 4');
    await expect(page.locator('#flags-stopped')).toBeHidden();
});

test('a tap that lands on the stopped screen as it opens starts nothing', async ({ page }) => {
    const { requests } = await open(page);
    await page.route(PICTURES, (route) => route.abort());
    await stopClock(page);
    await startRound(page);
    await page.locator('#flags-stopped-restart').click();
    await page.clock.runFor(300);
    await expect(page.locator('#flags-stopped')).toBeVisible();
    expect(roundsAsked(requests)).toHaveLength(1);
    await page.locator('#flags-stopped-restart').click();
    await expect.poll(() => roundsAsked(requests).length).toBe(2);
});

test('Nepal keeps its own outline, every other flag has a box', async ({ page }) => {
    await open(page, { edit: only(['np', 'uz', 'jp', 'br'], 4) });
    await keepOrder(page);
    await startRound(page);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    const image = page.locator('#flag-image');
    await expect(image).toHaveCSS('box-shadow', 'none');
    expect(await image.evaluate(({ width, height, naturalWidth, naturalHeight }) => [height > width, Math.abs(width / height - naturalWidth / naturalHeight) < 0.03])).toEqual([true, true]);

    await tapFlag(page, true);
    await page.clock.fastForward(1000);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await expect(image).toHaveAttribute('src', /\/uz\.svg$/);
    await expect(image).not.toHaveCSS('box-shadow', 'none');
});

test('a held Enter on an answer answers one question', async ({ page }) => {
    await open(page);
    await startRound(page);
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await page.keyboard.press('Tab');
    await page.locator(OPTION).nth(await answerIndex(page, true)).focus();
    await page.keyboard.down('Enter');
    await page.clock.fastForward(1000);
    await expect(page.locator('#q-number')).toHaveText('2 / 20');
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await expect(page.locator(OPTION).first()).toBeFocused();
    await page.keyboard.down('Enter');
    await page.keyboard.down('Enter');
    await expect(page.locator('#flag-options')).toHaveAttribute('data-state', 'open');
});

test('nothing readable names the country before the answer', async ({ page }) => {
    await open(page);
    await startRound(page);
    const readable = () => page.evaluate(() => {
        const copy = document.body.cloneNode(true);
        copy.querySelectorAll('script, style, template, #flag-options').forEach((node) => node.remove());
        const attributes = ['alt', 'title', 'aria-label', 'aria-description', 'placeholder'];
        const spoken = [...copy.querySelectorAll('*')].flatMap((node) => attributes.map((name) => node.getAttribute(name) ?? ''));

        return [document.title, copy.textContent, ...spoken].join('\n');
    });
    const shownName = () => page.evaluate(() => {
        const shown = document.getElementById('flag-image').getAttribute('src');

        return window.__FREE_GAME_CONFIG__.dataset.find(({ image }) => image === shown).name;
    });

    for (const right of [true, false, true]) {
        await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
        const name = await shownName();
        expect(await readable()).not.toContain(name);
        await expect(page.locator('#flag-image')).toHaveAttribute('alt', 'Bu bayroq qaysi davlatga tegishli?');
        await tapFlag(page, right);
        await expect(page.locator('#flags-live')).toHaveText(right ? `To'g'ri: ${name}` : `Noto'g'ri. To'g'ri javob: ${name}`);
        await page.clock.fastForward(1600);
    }
});

test('the last number of flags is chosen again and one press starts it', async ({ page }) => {
    const { requests } = await open(page);
    await page.locator('.flags-count:has(input[value="50"])').click();
    await startRound(page);
    expect(await page.evaluate((key) => localStorage.getItem(key), COUNT_KEY)).toBe('50');
    await page.reload();
    await page.locator('#ready-btn').waitFor();
    await expect(page.locator('input[name="flags-count"][value="50"]')).toBeChecked();
    await expect(page.locator('#total-val')).toHaveText('50');
    await startRound(page);
    expect(requests.filter(({ path }) => path.endsWith('/rounds')).at(-1).body).toMatch(/level\D+50\b/);
});

const shortRound = async (page, options = {}) => {
    const game = await open(page, { edit: only(['uz', 'jp', 'qa', 'br'], 4), ...options });
    await startRound(page);

    for (let question = 0; question < 4; question += 1) {
        await tapFlag(page, true);
        await page.clock.fastForward(1000);
    }

    await awaitResult(page);

    return game;
};

test('"play again" starts a round of the same number at once', async ({ page }) => {
    const { requests } = await shortRound(page);
    await page.locator('#result-restart-btn').click();
    await expect(page.locator('#resultWindow')).toBeHidden();
    await expect(page.locator(`${OPTION}:enabled`)).toHaveCount(4);
    await expect(page.locator('#q-number')).toHaveText('1 / 4');
    await expect(page.locator('#correct-val')).toHaveText('0');
    expect(roundsAsked(requests)).toHaveLength(2);
    expect(roundsAsked(requests).at(-1).body).toMatch(/level\D+4\b/);
    await page.locator('#flags-view-settings').click();
    await expect(page.locator('#flags-leaderboard-btn')).toBeVisible();
    await expect(page.locator('#flags-setup-btn')).toBeHidden();
});

test('"play again" that is refused lands in the setup with the reason', async ({ page }) => {
    let asked = 0;
    await shortRound(page, { answer: { '/rounds': () => {
        asked += 1;

        return asked === 1 ? { ok: true, round_token: 'round' } : { status: 503, body: {} };
    } } });
    await page.locator('#result-restart-btn').click();
    await expect(page.locator('#flags-empty-state')).toContainText('Xavfsiz start tekshiruvi bajarilmadi');
    await expect(page.locator('#resultWindow')).toBeHidden();
    await expect(page.locator('#ready-btn')).toBeEnabled();
    await expect(page.locator('#result-restart-btn')).not.toHaveAttribute('aria-busy');
    await expect(page.locator('#ready-btn')).toBeFocused();
});

test('a start that fails late leaves the name being typed alone', async ({ page }) => {
    const waiting = [];
    await open(page, { answer: { '/rounds': () => new Promise((resolve) => { waiting.push(() => resolve({ status: 503, body: {} })); }) } });
    await page.locator('#ready-btn').click();
    await expect.poll(() => waiting.length).toBe(1);
    await page.locator('#edit-name-btn').click();
    await expect(page.locator('#player-name')).toBeVisible();
    await page.clock.runFor(500);
    await page.locator('#player-name').fill('Ada');
    waiting[0]();
    await expect.poll(async () => {
        await page.clock.runFor(1000);

        return waiting.length;
    }).toBe(2);
    waiting[1]();
    await expect(page.locator('#ready-btn')).not.toHaveAttribute('aria-busy');
    await page.keyboard.type(' Bek');
    await expect(page.locator('#player-name')).toHaveValue('Ada Bek');
});

test('the settings card leads back to the number of flags after a round, never during one', async ({ page }) => {
    const { requests } = await open(page, { edit: only(['uz', 'jp', 'qa', 'br'], 4) });
    const row = page.locator('#flags-setup-btn');
    const gear = page.locator('#flags-view-settings');
    await gear.click();
    await expect(row).toBeHidden();
    await gear.click();
    await startRound(page);
    await gear.click();
    await expect(page.locator('#flags-leaderboard-btn')).toBeVisible();
    await expect(row).toBeHidden();
    await gear.click();

    for (let question = 0; question < 4; question += 1) {
        await tapFlag(page, true);
        await page.clock.fastForward(1000);
    }

    await awaitResult(page);
    await gear.click();
    await row.click();
    await expect(page.locator('#resultWindow')).toBeHidden();
    await expect(page.locator('input[name="flags-count"]:checked')).toBeFocused();
    await expect(page.locator('#ready-btn')).toBeVisible();
    expect(roundsAsked(requests)).toHaveLength(1);
});

for (const locale of ['uz', 'ru', 'en', 'de', 'es']) {
    test(`${locale}: the end window is whole on the lowest screen with a new record`, async ({ page }) => {
        await shortRound(page, { locale });
        await expect(page.locator('[data-result-badge]')).toBeVisible();

        for (const [width, height] of [[568, 320], [740, 360], [320, 568]]) {
            await page.setViewportSize({ width, height });
            await expect.poll(() => page.locator('#resultWindow').evaluate((node) => {
                const last = node.querySelector('[data-result-fact-item="streak"]').getBoundingClientRect();

                return node.scrollHeight <= node.clientHeight + 1 && last.bottom <= innerHeight;
            }), { message: `${width}x${height}` }).toBe(true);
        }
    });
}

test('the bar names the number of flags in the setup only', async ({ page }) => {
    await open(page);
    await expect(page.locator('.flags-stat--total')).toBeVisible();
    await startRound(page);
    await expect(page.locator('.flags-stat--total')).toBeHidden();
    await expect(page.locator('#q-number')).toHaveText('1 / 20');
});

test('the flags of the setup are small, silent and never make it scroll', async ({ page }) => {
    let bytes = 0;
    const read = [];
    page.on('response', (response) => PICTURES.test(response.url()) && read.push(response.body().then((body) => {
        bytes += gzipSync(body, { level: 9 }).length;
    })));
    await open(page, { locale: 'ru', consent: 'none' });
    await Promise.all(read);
    expect(read).toHaveLength(STRIP.length);
    expect(bytes).toBeLessThan(20_000);
    expect(await page.locator('.flags-strip img').evaluateAll((images) => images.every((image) => image.alt === ''
        && Math.abs(image.width / image.height - image.naturalWidth / image.naturalHeight) < 0.05
        && Math.abs(image.getAttribute('width') / image.getAttribute('height') - image.naturalWidth / image.naturalHeight) < 0.01))).toBe(true);

    const strip = {};
    for (const [width, height] of SIZES) {
        await page.setViewportSize({ width, height });
        await expect.poll(() => page.locator('#flags-setup').evaluate((root) => {
            const scroller = root.querySelector('[data-setup-scroll]');

            return getComputedStyle(root.querySelector('.flags-strip')).display === 'none' || scroller.scrollHeight <= scroller.clientHeight + 1;
        }), { message: `${width}x${height}` }).toBe(true);
        strip[`${width}x${height}`] = await page.locator('.flags-strip').isVisible();
    }

    expect(strip).toMatchObject({ '320x568': false, '360x640': false, '568x320': false, '844x390': false, '390x844': true, '1366x641': true, '1504x725': true });
});

test('a refused start says so in the window and can be pressed again', async ({ page }) => {
    await open(page, { answer: { '/rounds': { status: 403, body: { ok: false } } } });
    await page.locator('#ready-btn').click();
    await expect(page.locator('#flags-empty-state')).toBeVisible();
    await expect(page.locator('#flags-empty-state')).toContainText('Xavfsiz start tekshiruvi bajarilmadi');
    await expect(page.locator('#ready-btn')).toBeEnabled();
    await expect(page.locator('#game-screen')).toBeHidden();
});

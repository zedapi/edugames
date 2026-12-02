import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PROFILE_PAGE_SCRIPT = path.resolve(HERE, '../../resources/js/pages/profile-page.js');
const PENDING_SECURITY_ACTION_SCRIPT = path.resolve(HERE, '../../resources/js/lib/pending-security-action.js');
const PAYMENTS_VIEW = path.resolve(HERE, '../../resources/views/pages/billing/history.blade.php');
const BUILD_DIR = path.resolve(HERE, '../../public/build');

const ORIGIN = 'https://dashboard-tabs.test';

function manifestAsset(entry) {
    const manifest = JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'));

    return `/build/${manifest[entry].file}`;
}

function paymentScript() {
    const view = readFileSync(PAYMENTS_VIEW, 'utf8');
    const start = view.indexOf('window.paymentRefundRequest =');
    const end = view.indexOf("        document.addEventListener('click'", start);

    return view.slice(start, end);
}

test('profile history tab selects the login-history panel state', async ({ page }) => {
    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/profile') {
            return route.fulfill({
                contentType: 'text/html',
                body: '<!doctype html><meta name="csrf-token" content="test"><script type="module" src="/profile-page.js"></script>',
            });
        }

        if (pathname === '/profile-page.js') {
            return route.fulfill({ contentType: 'text/javascript', path: PROFILE_PAGE_SCRIPT });
        }

        if (pathname === '/lib/pending-security-action') {
            return route.fulfill({ contentType: 'text/javascript', path: PENDING_SECURITY_ACTION_SCRIPT });
        }

        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ data: { entries: [], meta: {} } }) });
    });

    await page.goto(`${ORIGIN}/profile`);
    await page.waitForFunction(() => typeof window.profilePage === 'function');

    await page.evaluate(() => {
        window.__app = window.profilePage({
            profile: { id: 1, name: 'Owner', username: 'owner', email: 'owner@example.test', emailChange: {}, security: {} },
            devices: { current: null, others: [] },
            loginHistory: [],
            loginHistoryMeta: { currentPage: 1, lastPage: 1, perPage: 20, total: 0 },
            routes: { loginHistory: '/api/history' },
        });
        window.__app.init();
        window.__app.selectProfileSection('history');
    });

    await expect.poll(() => page.evaluate(() => ({
        activeSection: window.__app.activeSection,
        sessionPanel: window.__app.sessionPanel,
    }))).toEqual({ activeSection: 'history', sessionPanel: 'history' });

    await expect.poll(() => page.evaluate(() => {
        window.__app.loginHistoryMeta = { currentPage: 8, lastPage: 10, perPage: 20, total: 200 };

        return window.__app.loginHistoryPageItems().map((item) => item.ellipsis ? '...' : item.page);
    })).toEqual([1, '...', 6, 7, 8, 9, 10]);
});

test('payments tab buttons switch panels without navigation', async ({ page }) => {
    await page.setContent(`<!doctype html>
        <html>
            <body>
                <button id="payments-tab-history" type="button">History</button>
                <button id="payments-tab-auto" type="button">Auto</button>
                <section id="payments-panel-history">History panel</section>
                <section id="payments-panel-auto" hidden>Auto panel</section>
                <script>${paymentScript()}</script>
                <script>
                    window.__app = window.paymentHistoryPage({ texts: { payment: 'Payment :reference' } });
                    const render = () => {
                        document.getElementById('payments-panel-history').hidden = window.__app.activePaymentTab !== 'history';
                        document.getElementById('payments-panel-auto').hidden = window.__app.activePaymentTab !== 'auto';
                    };
                    document.getElementById('payments-tab-history').addEventListener('click', () => {
                        window.__app.selectPaymentTab('history');
                        render();
                    });
                    document.getElementById('payments-tab-auto').addEventListener('click', () => {
                        window.__app.selectPaymentTab('auto');
                        render();
                    });
                    render();
                </script>
            </body>
        </html>`, { waitUntil: 'domcontentloaded' });

    const initialUrl = page.url();
    await expect(page.locator('#payments-panel-history')).toBeVisible();
    await expect(page.locator('#payments-panel-auto')).toBeHidden();

    await page.locator('#payments-tab-auto').click();
    await expect(page.locator('#payments-panel-auto')).toBeVisible();
    await expect(page.locator('#payments-panel-history')).toBeHidden();
    expect(page.url()).toBe(initialUrl);
});

test('refund request modal uses the wider responsive dialog shell', async ({ page }) => {
    await page.context().route(`${ORIGIN}/build/**`, async (route) => {
        const assetPath = path.join(BUILD_DIR, new URL(route.request().url()).pathname.replace('/build/', ''));

        return route.fulfill({ path: assetPath });
    });

    await page.setViewportSize({ width: 1040, height: 760 });
    await page.setContent(`<!doctype html>
        <html>
            <head>
                <base href="${ORIGIN}/">
                <link rel="stylesheet" href="${manifestAsset('resources/css/app.css')}">
            </head>
            <body>
                <div class="fixed inset-0 flex items-center justify-center overflow-y-auto bg-gray-950/55 px-4 py-6">
                    <section data-dialog class="relative flex w-full max-w-[34rem] flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white text-left shadow-theme-xl sm:max-w-[36rem]">
                        <header class="flex items-center justify-between gap-3 border-b border-gray-100 px-5 py-4">
                            <h3 class="min-w-0 text-base font-semibold leading-6 text-gray-900 sm:text-lg">Pulni qaytarishni so'rash</h3>
                            <button class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-500">x</button>
                        </header>
                        <div class="flex items-start gap-4 px-5 py-5">
                            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-600 ring-4 ring-brand-100/70"></div>
                            <div class="min-w-0 pt-0.5 text-sm leading-6 text-gray-600">
                                <p>Yordam markazi so'rovingizni ko'rib chiqadi. Agar u tasdiqlansa, bu to'lovning to'liq summasi qaytariladi.</p>
                                <form class="mt-3">
                                    <p class="font-mono text-xs font-semibold tracking-[0.08em] text-gray-500">to'lov</p>
                                    <label class="mt-3 block">
                                        <span class="mb-1.5 block text-sm font-medium text-gray-700">So'rov sababi</span>
                                        <textarea rows="5" class="w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm text-gray-800 shadow-theme-xs"></textarea>
                                    </label>
                                </form>
                            </div>
                        </div>
                        <footer class="flex flex-col gap-3 border-t border-gray-100 px-5 py-4 sm:flex-row sm:justify-end sm:[&>*]:w-auto sm:[&_button]:w-auto">
                            <button class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700">Bekor qilish</button>
                            <button class="inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white">Yuborish</button>
                        </footer>
                    </section>
                </div>
            </body>
        </html>`, { waitUntil: 'domcontentloaded' });

    const desktopMetrics = await page.locator('[data-dialog]').boundingBox();
    expect(desktopMetrics.width).toBeGreaterThanOrEqual(570);
    await expect(page.locator('textarea')).toBeVisible();

    await page.setViewportSize({ width: 390, height: 760 });
    const mobileMetrics = await page.locator('[data-dialog]').boundingBox();
    expect(mobileMetrics.width).toBeLessThanOrEqual(358);
    expect(mobileMetrics.x).toBeGreaterThanOrEqual(16);
});

test('Lemon Squeezy logo renders optically larger inside the payment card', async ({ page }) => {
    await page.context().route(`${ORIGIN}/build/**`, async (route) => {
        const assetPath = path.join(BUILD_DIR, new URL(route.request().url()).pathname.replace('/build/', ''));

        return route.fulfill({ path: assetPath });
    });

    await page.setViewportSize({ width: 390, height: 300 });
    await page.setContent(`<!doctype html>
        <html>
            <head>
                <base href="${ORIGIN}/">
                <link rel="stylesheet" href="${manifestAsset('resources/css/app.css')}">
            </head>
            <body>
                <div class="flex h-16 w-[224px] items-center justify-center overflow-hidden rounded-[10px] border border-gray-200 bg-white px-4">
                    <img data-logo src="/images/payments/lemon-squeezy-wordmark.webp" width="560" height="560" class="h-10 max-w-[142px] scale-[3.6] object-contain">
                </div>
            </body>
        </html>`, { waitUntil: 'domcontentloaded' });

    const logoBox = await page.locator('[data-logo]').boundingBox();
    expect(logoBox.width).toBeGreaterThanOrEqual(140);
    expect(logoBox.height).toBeGreaterThanOrEqual(140);
});

test('landing scroll restore keeps normal navigation at the hero and restores reloads', async ({ page }) => {
    await page.context().route(`${ORIGIN}/build/**`, async (route) => {
        const assetPath = path.join(BUILD_DIR, new URL(route.request().url()).pathname.replace('/build/', ''));

        return route.fulfill({ path: assetPath });
    });
    await page.context().route(`${ORIGIN}/uz`, async (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html>
            <html lang="uz">
                <body>
                    <div class="app-shell-main" style="height: 360px; overflow-y: auto;">
                        <main data-landing-scroll-restore style="height: 1800px;">
                            <section data-hero style="height: 360px;">Hero</section>
                            <footer style="margin-top: 1100px;">Footer</footer>
                        </main>
                    </div>
                    <script type="module" src="${manifestAsset('resources/js/app.js')}"></script>
                </body>
            </html>`,
    }));

    await page.addInitScript(() => {
        window.sessionStorage.setItem('edugames:landing-scroll:/', '900');
    });

    await page.goto(`${ORIGIN}/uz`);
    await page.waitForFunction(() => window.__edugamesAlpineStarted === true);
    await page.waitForTimeout(100);
    await expect.poll(() => page.locator('.app-shell-main').evaluate((el) => el.scrollTop)).toBe(0);

    await page.locator('.app-shell-main').evaluate((el) => {
        el.scrollTop = 640;
    });
    await page.reload();
    await page.waitForFunction(() => window.__edugamesAlpineStarted === true);
    await expect.poll(() => page.locator('.app-shell-main').evaluate((el) => el.scrollTop)).toBeGreaterThan(500);
});

test('mobile profile history filters and details modal stay usable above the bottom nav', async ({ page }) => {
    await page.context().route(`${ORIGIN}/build/**`, async (route) => {
        const assetPath = path.join(BUILD_DIR, new URL(route.request().url()).pathname.replace('/build/', ''));

        return route.fulfill({ path: assetPath });
    });

    await page.setViewportSize({ width: 390, height: 760 });
    await page.setContent(`<!doctype html>
        <html>
            <head>
                <base href="${ORIGIN}/">
                <link rel="stylesheet" href="${manifestAsset('resources/css/app.css')}">
            </head>
            <body style="--app-header-offset:72px;--app-bottom-nav-height:4rem;">
                <div class="profile-login-history-filters grid min-w-0 grid-cols-3 gap-1 rounded-xl bg-gray-100 p-1">
                    <button class="inline-flex min-h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold"><span class="sr-only sm:not-sr-only">Kirish tarixi</span></button>
                    <button class="inline-flex min-h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold"><span class="sr-only sm:not-sr-only">Muvaffaqiyatli kirish</span></button>
                    <button class="inline-flex min-h-10 min-w-0 items-center justify-center gap-1.5 rounded-lg px-2 py-2 text-sm font-semibold"><span class="sr-only sm:not-sr-only">Muvaffaqiyatsiz urinish</span></button>
                </div>
                <div class="fixed inset-0 z-[100120] flex items-start justify-center overflow-y-auto bg-gray-950/55 px-4 pb-[calc(var(--app-bottom-nav-height,0px)+env(safe-area-inset-bottom)+0.75rem)] pt-[calc(var(--app-header-offset)+0.25rem)]">
                    <section data-dialog class="flex max-h-[min(calc(100dvh_-_var(--app-header-offset,0px)_-_var(--app-bottom-nav-height,0px)_-_1rem),42rem)] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xl">
                        <header class="flex items-start justify-between gap-4 border-b border-gray-200 px-5 py-4"><h3>Shaxsiy ma'lumotlarni tahrirlash</h3></header>
                        <div class="profile-details-modal-body overflow-y-auto px-5 py-5">
                            <div style="height: 720px;">
                                <span class="inline-flex h-12 w-12 items-center justify-center overflow-hidden rounded-full bg-white ring-1 ring-gray-200">
                                    <img data-profile-country-flag src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' fill='%230099ff'/%3E%3C/svg%3E" class="h-8 w-8 rounded-sm object-cover">
                                </span>
                            </div>
                        </div>
                        <footer class="profile-details-modal-actions flex flex-col gap-3 border-t border-gray-200 px-5 py-4 sm:flex-row sm:justify-end">
                            <button class="inline-flex h-11 w-full items-center justify-center rounded-xl border border-gray-200">Bekor qilish</button>
                            <button class="inline-flex h-11 w-full items-center justify-center rounded-xl bg-brand-500 text-white">Saqlash</button>
                        </footer>
                    </section>
                </div>
                <nav class="mobile-bottom-nav fixed bottom-0 left-0 right-0 h-16 bg-white"></nav>
            </body>
        </html>`, { waitUntil: 'domcontentloaded' });

    const filterRows = await page.locator('.profile-login-history-filters button').evaluateAll((buttons) => buttons.map((button) => button.getBoundingClientRect().top));
    expect(new Set(filterRows.map((top) => Math.round(top))).size).toBe(1);

    const dialogBox = await page.locator('[data-dialog]').boundingBox();
    const actionsBox = await page.locator('.profile-details-modal-actions').boundingBox();
    const flagBox = await page.locator('[data-profile-country-flag]').boundingBox();

    expect(dialogBox.y).toBeLessThanOrEqual(82);
    expect(actionsBox.y + actionsBox.height).toBeLessThanOrEqual(696);
    expect(flagBox.width).toBeGreaterThanOrEqual(28);
    expect(flagBox.height).toBeGreaterThanOrEqual(28);
});

test('profile session and history descriptions align below the heading copy', async ({ page }) => {
    await page.context().route(`${ORIGIN}/build/**`, async (route) => {
        const assetPath = path.join(BUILD_DIR, new URL(route.request().url()).pathname.replace('/build/', ''));

        return route.fulfill({ path: assetPath });
    });

    await page.setViewportSize({ width: 1120, height: 720 });
    await page.setContent(`<!doctype html>
        <html>
            <head>
                <base href="${ORIGIN}/">
                <link rel="stylesheet" href="${manifestAsset('resources/css/app.css')}">
            </head>
            <body>
                <section class="rounded-2xl border border-gray-200 bg-white p-5">
                    <div class="dashboard-page-header">
                        <div class="dashboard-page-heading">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-50 text-brand-600 ring-1 ring-gray-100"></span>
                            <div class="dashboard-page-copy">
                                <h2 class="text-base font-semibold text-gray-800">Активные сеансы</h2>
                                <p data-desc class="dashboard-page-subtitle">Проверяйте каждый активный вход отдельно.</p>
                            </div>
                        </div>
                    </div>
                </section>
            </body>
        </html>`, { waitUntil: 'domcontentloaded' });

    const headingBox = await page.locator('h2').boundingBox();
    const descBox = await page.locator('[data-desc]').boundingBox();

    expect(Math.abs(descBox.x - headingBox.x)).toBeLessThanOrEqual(1);
});

test('materials tab buttons fetch panels without full navigation and initialize nested Alpine', async ({ page }) => {
    await page.context().route(`${ORIGIN}/build/**`, async (route) => {
        const assetPath = path.join(BUILD_DIR, new URL(route.request().url()).pathname.replace('/build/', ''));

        return route.fulfill({ path: assetPath });
    });
    await page.context().route(`${ORIGIN}/uz/materials/public?panel=1`, async (route) => route.fulfill({
        contentType: 'text/html',
        body: '<div data-materials-panel="public"><p>Public fragment</p></div>',
    }));
    await page.context().route(`${ORIGIN}/uz/materials/saved?panel=1`, async (route) => route.fulfill({
        contentType: 'text/html',
        body: '<div data-materials-panel="mine" x-data="{ ready: true }"><p x-text="ready ? `Saved fragment ready` : ``"></p></div>',
    }));
    await page.context().route(`${ORIGIN}/materials-tabs`, async (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html>
        <html>
            <head><base href="${ORIGIN}/"></head>
            <body>
                <section x-data="materialsTabbedPage({
                    initialTab: 'public',
                    routes: { public: '/uz/materials/public', mine: '/uz/materials/saved' },
                })">
                    <button id="materials-tab-public" type="button" @click.prevent="selectTab('public')">Public</button>
                    <button id="materials-tab-mine" type="button" @click.prevent="selectTab('mine')">Mine</button>
                    <div x-ref="panel" data-materials-panel-host @click="handlePanelClick($event)">
                        <div data-materials-panel="public"><p>Initial public</p></div>
                    </div>
                </section>
                <script type="module" src="${manifestAsset('resources/js/app.js')}"></script>
            </body>
        </html>`,
    }));

    await page.goto(`${ORIGIN}/materials-tabs`, { waitUntil: 'domcontentloaded' });

    await page.waitForFunction(() => window.__edugamesAlpineStarted === true);
    const initialUrl = page.url();

    await page.locator('#materials-tab-mine').click();

    await expect(page.locator('[data-materials-panel="mine"]')).toBeVisible();
    await expect(page.getByText('Saved fragment ready')).toBeVisible();
    expect(page.url()).not.toBe(initialUrl);
    expect(new URL(page.url()).pathname).toBe('/uz/materials/saved');
});

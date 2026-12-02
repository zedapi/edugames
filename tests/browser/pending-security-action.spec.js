import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PROFILE_PAGE_SCRIPT = path.resolve(HERE, '../../resources/js/pages/profile-page.js');
const PENDING_SECURITY_ACTION_SCRIPT = path.resolve(HERE, '../../resources/js/lib/pending-security-action.js');

const ORIGIN = 'https://profile-harness.test';
const GOOGLE_ORIGIN = 'https://accounts.google-harness.test';
const GOOGLE_CONFIRM_URL = `${GOOGLE_ORIGIN}/o/oauth2/v2/auth`;
const STORAGE_KEY = 'edugames:profile:pending-security-action';
const ACCOUNT_A = '100000001';
const ACCOUNT_B = '100000002';
const SETTLED_PATH = '/api/boot-settled';
const NEW_EMAIL = 'new-owner@example.test';

const HARNESS_HTML = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="csrf-token" content="harness-token"><title>profile harness</title></head>
<body><script type="module" src="/profile-page.js"></script><script type="module" src="/boot.js"></script></body></html>`;

const BOOT_SCRIPT = `
const params = new URLSearchParams(window.location.search);
window.__app = window.profilePage({
    profile: {
        id: params.get('account') || '${ACCOUNT_A}',
        name: 'QA Owner',
        username: 'qa_owner',
        email: 'owner@example.test',
        emailChange: { remainingDays: 0, pendingEmail: params.get('pendingEmail') },
        telegram: { connected: params.get('telegram') === '1' },
        security: {},
    },
    devices: { current: { id: 1, name: 'This browser' }, others: [{ id: 2, name: 'Other browser' }] },
    recentAuthenticationConfirmed: params.get('confirmed') === '1',
    routes: {
        devices: '/api/devices',
        destroyDevice: '/api/devices/__DEVICE__',
        terminateOtherSessions: '/api/devices/others',
        telegramChallenge: '/api/telegram/challenge',
        telegramDisconnect: '/api/telegram',
        requestEmailChange: '/api/email/request',
        verifyEmailChange: '/api/email/verify',
    },
    messages: { emailSessionExpired: 'The email change session expired.' },
    homeUrl: '/',
});
window.__app.init();
fetch('${SETTLED_PATH}');
`;

const RECENT_AUTH = {
    status: 403,
    body: {
        code: 'recent_auth_required',
        message: 'Confirm your password to continue.',
        data: { confirm_url: `${ORIGIN}/confirm`, password_confirmation_available: true },
    },
};

const RECENT_AUTH_GOOGLE = {
    status: 403,
    body: {
        code: 'recent_auth_required',
        message: 'Confirm with Google to continue.',
        data: { confirm_url: GOOGLE_CONFIRM_URL, password_confirmation_available: false },
    },
};

const EMAIL_CODE_SENT = {
    status: 200,
    body: {
        message: 'Verification code sent.',
        data: { email_change: { status: 'pending', pending_email: NEW_EMAIL, remaining_days: 0 } },
    },
};

const harnessUrl = (account, query = {}) => {
    const url = new URL(`${ORIGIN}/profile`);
    url.searchParams.set('account', account);
    Object.entries(query).forEach(([key, value]) => url.searchParams.set(key, value));

    return url.toString();
};

async function setupHarness(page) {
    const harness = { api: {}, calls: [], googleReturnUrl: harnessUrl(ACCOUNT_A, { confirmed: '1' }) };

    const nextStub = (pathname) => {
        const entry = harness.api[pathname];

        if (Array.isArray(entry)) {
            return entry.length > 1 ? entry.shift() : entry[0];
        }

        return entry || { status: 200, body: { data: {} } };
    };

    await page.context().route(`${GOOGLE_ORIGIN}/**`, (route) => route.fulfill({
        contentType: 'text/html',
        body: `<!doctype html><title>google</title><script>location.replace(${JSON.stringify(harness.googleReturnUrl)})</script>`,
    }));

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/profile') {
            return route.fulfill({ contentType: 'text/html', body: HARNESS_HTML });
        }

        if (pathname === '/profile-page.js') {
            return route.fulfill({ contentType: 'text/javascript', path: PROFILE_PAGE_SCRIPT });
        }

        if (pathname === '/lib/pending-security-action') {
            return route.fulfill({ contentType: 'text/javascript', path: PENDING_SECURITY_ACTION_SCRIPT });
        }

        if (pathname === '/boot.js') {
            return route.fulfill({ contentType: 'text/javascript', body: BOOT_SCRIPT });
        }

        if (pathname === '/confirm' || pathname === '/telegram-deep-link') {
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>stub</title>' });
        }

        if (pathname !== SETTLED_PATH) {
            harness.calls.push(`${request.method()} ${pathname}`);
        }

        const stub = nextStub(pathname);

        return route.fulfill({
            status: stub.status,
            contentType: 'application/json',
            body: JSON.stringify(stub.body),
        });
    });

    harness.boot = async (account, query = {}) => {
        const settled = page.waitForResponse((response) => response.url().endsWith(SETTLED_PATH));
        await page.goto(harnessUrl(account, query));
        await settled;
    };

    harness.storedRecord = () => page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY);

    harness.snapshot = () => page.evaluate(() => ({
        section: window.__app.activeSection,
        modal: window.__app.detailsModalOpen,
        editing: window.__app.editingPendingEmail,
        newEmail: window.__app.form.newEmail,
        code: window.__app.form.emailCode,
        pendingEmail: window.__app.profile.emailChange?.pendingEmail ?? null,
    }));

    return harness;
}

async function runBlockedAction(page, harness, account, trigger, query = {}, triggerArg = null) {
    await harness.boot(account, query);
    await page.evaluate(trigger, triggerArg);
    await page.waitForURL(`${ORIGIN}/confirm`);
}

test('discards a pending action stored by a different account', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/devices/others'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.terminateOtherSessions();
    });
    expect(await harness.storedRecord()).toContain(ACCOUNT_A);

    harness.calls.length = 0;
    await harness.boot(ACCOUNT_B);

    expect(harness.calls).toEqual([]);
    expect(await harness.storedRecord()).toBeNull();
});

test('resumes the blocked session termination for the initiating account', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/devices/others'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.terminateOtherSessions();
    });

    harness.calls.length = 0;
    delete harness.api['/api/devices/others'];
    await harness.boot(ACCOUNT_A, { confirmed: '1' });

    await expect.poll(() => harness.calls).toContain('DELETE /api/devices/others');
    expect(await harness.storedRecord()).toBeNull();
});

test('resumes the blocked single-session revocation on the sessions tab', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/devices/2'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.revokeDevice(2);
    });

    expect(JSON.parse(await harness.storedRecord())).toMatchObject({
        action: 'revokeDevice',
        deviceId: 2,
        accountId: ACCOUNT_A,
    });

    harness.calls.length = 0;
    delete harness.api['/api/devices/2'];
    await harness.boot(ACCOUNT_A, { confirmed: '1' });

    await expect.poll(() => harness.calls).toContain('DELETE /api/devices/2');
    expect(await page.evaluate(() => window.__app.activeSection)).toBe('sessions');
});

test('registers and resumes a Telegram connect continuation', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/telegram/challenge'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.connectTelegram();
    });

    expect(JSON.parse(await harness.storedRecord())).toMatchObject({
        action: 'connectTelegram',
        accountId: ACCOUNT_A,
    });

    harness.calls.length = 0;
    harness.api['/api/telegram/challenge'] = {
        status: 200,
        body: { data: { telegram: { deep_link: `${ORIGIN}/telegram-deep-link` } } },
    };
    await harness.boot(ACCOUNT_A, { confirmed: '1' });

    await expect.poll(() => harness.calls).toContain('POST /api/telegram/challenge');
});

test('resumes a Telegram disconnect on the security tab', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/telegram'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.disconnectTelegram();
    }, { telegram: '1' });

    expect(JSON.parse(await harness.storedRecord())).toMatchObject({
        action: 'disconnectTelegram',
        accountId: ACCOUNT_A,
    });

    harness.calls.length = 0;
    harness.api['/api/telegram'] = { status: 200, body: { data: { telegram: { connected: false } } } };
    await harness.boot(ACCOUNT_A, { telegram: '1', confirmed: '1' });

    await expect.poll(() => harness.calls).toContain('DELETE /api/telegram');
    expect(await page.evaluate(() => window.__app.activeSection)).toBe('security');
});

test('replays the blocked email-change request after the password challenge', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/email/request'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, (email) => {
        window.__app.detailsModalOpen = true;
        window.__app.form.newEmail = email;
        window.__app.requestEmailChange();
    }, {}, NEW_EMAIL);

    expect(JSON.parse(await harness.storedRecord())).toMatchObject({
        action: 'openEmailChange',
        email: NEW_EMAIL,
        accountId: ACCOUNT_A,
    });

    harness.calls.length = 0;
    harness.api['/api/email/request'] = EMAIL_CODE_SENT;
    await harness.boot(ACCOUNT_A, { confirmed: '1' });

    await expect.poll(() => harness.calls).toEqual(['POST /api/email/request']);
    await expect.poll(harness.snapshot).toMatchObject({
        section: 'profile',
        modal: true,
        editing: false,
        pendingEmail: NEW_EMAIL,
        code: '',
    });
    expect(await harness.storedRecord()).toBeNull();
});

test('replays the blocked email-change request across the Google re-auth round trip', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/email/request'] = [RECENT_AUTH_GOOGLE, EMAIL_CODE_SENT];

    await harness.boot(ACCOUNT_A);
    const returned = page.waitForResponse((response) => response.url().endsWith(SETTLED_PATH));
    await page.evaluate((email) => {
        window.__app.detailsModalOpen = true;
        window.__app.form.newEmail = email;
        window.__app.requestEmailChange();
    }, NEW_EMAIL);
    await returned;

    expect(page.url()).toContain('confirmed=1');
    await expect.poll(() => harness.calls).toEqual([
        'POST /api/email/request',
        'POST /api/email/request',
    ]);
    await expect.poll(harness.snapshot).toMatchObject({ modal: true, pendingEmail: NEW_EMAIL });
    expect(await harness.storedRecord()).toBeNull();
});

test('re-opens the email-change form when the replayed request is rejected', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/email/request'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, (email) => {
        window.__app.detailsModalOpen = true;
        window.__app.form.newEmail = email;
        window.__app.requestEmailChange();
    }, {}, NEW_EMAIL);

    harness.calls.length = 0;
    harness.api['/api/email/request'] = {
        status: 422,
        body: { code: 'validation_failed', message: 'That address is taken.', errors: { email: ['That address is taken.'] } },
    };
    await harness.boot(ACCOUNT_A, { confirmed: '1' });

    await expect.poll(() => harness.calls).toEqual(['POST /api/email/request']);
    await expect.poll(harness.snapshot).toMatchObject({
        section: 'profile',
        modal: true,
        editing: true,
        newEmail: NEW_EMAIL,
        pendingEmail: null,
    });
});

test('re-opens email verification without storing or replaying the code', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/email/verify'] = RECENT_AUTH;
    const pendingEmail = { pendingEmail: NEW_EMAIL };

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.form.emailCode = '123456';
        window.__app.verifyEmailChange();
    }, pendingEmail);

    const raw = await harness.storedRecord();
    expect(JSON.parse(raw)).toEqual({ action: 'openEmailVerify', accountId: ACCOUNT_A, at: expect.any(Number) });
    expect(raw).not.toContain('123456');

    harness.calls.length = 0;
    await harness.boot(ACCOUNT_A, { ...pendingEmail, confirmed: '1' });

    expect(harness.calls).toEqual([]);
    expect(await harness.snapshot()).toMatchObject({
        section: 'profile',
        modal: true,
        editing: false,
        code: '',
    });
});

test('re-opens the email section when the pending change expired during the challenge', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/email/verify'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.form.emailCode = '123456';
        window.__app.verifyEmailChange();
    }, { pendingEmail: NEW_EMAIL });

    harness.calls.length = 0;
    const toasts = [];
    await page.exposeFunction('__recordToast', (message) => toasts.push(message));
    await page.addInitScript(() => {
        window.addEventListener('toast', (event) => window.__recordToast(event.detail?.message));
    });
    await harness.boot(ACCOUNT_A, { confirmed: '1' });

    expect(harness.calls).toEqual([]);
    expect(await harness.snapshot()).toMatchObject({
        section: 'profile',
        modal: true,
        editing: true,
        code: '',
        pendingEmail: null,
    });
    await expect.poll(() => toasts).toContain('The email change session expired.');
});

test('discards malformed, unknown, and expired pending actions', async ({ page }) => {
    const harness = await setupHarness(page);
    await harness.boot(ACCOUNT_A);

    const records = [
        { action: 'constructor', accountId: ACCOUNT_A },
        { action: 'revokeDevice', deviceId: 'not-a-number', accountId: ACCOUNT_A },
        { action: 'terminateOtherSessions', accountId: ACCOUNT_A, at: Date.now() - 600000 },
    ];

    for (const record of records) {
        await page.evaluate(
            ([key, value]) => window.sessionStorage.setItem(key, JSON.stringify(value)),
            [STORAGE_KEY, { at: Date.now(), ...record }],
        );

        harness.calls.length = 0;
        await harness.boot(ACCOUNT_A, { confirmed: '1' });

        expect(harness.calls).toEqual([]);
        expect(await harness.storedRecord()).toBeNull();
    }
});

test('clears a pending action when reauthentication is cancelled', async ({ page }) => {
    const harness = await setupHarness(page);
    harness.api['/api/devices/others'] = RECENT_AUTH;

    await runBlockedAction(page, harness, ACCOUNT_A, () => {
        window.__app.terminateOtherSessions();
    });

    harness.calls.length = 0;
    await harness.boot(ACCOUNT_A);

    expect(harness.calls).toEqual([]);
    expect(await harness.storedRecord()).toBeNull();
});

test('opens the email change form when the add-email link targets it', async ({ page }) => {
    const harness = await setupHarness(page);
    const settled = page.waitForResponse((response) => response.url().endsWith(SETTLED_PATH));

    await page.goto(`${harnessUrl(ACCOUNT_A)}#email-change`);
    await settled;

    expect(await harness.snapshot()).toMatchObject({ section: 'profile', modal: true });
});

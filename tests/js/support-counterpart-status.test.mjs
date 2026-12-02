import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const pageSource = appSource.slice(
    appSource.indexOf('window.supportTicketPage = '),
    appSource.indexOf('\nwindow.supportAttachmentUpload = '),
);

const LABELS = {
    online: 'Onlayn',
    typing: 'Yozmoqda...',
    lastSeen: 'Oxirgi faollik: :time',
    siteLastActive: 'Saytda oxirgi faollik: :time',
};

function loadPage({ counterpart, showCounterpartPresence = true }) {
    const context = {
        window: { addEventListener() {}, setTimeout, clearTimeout, requestAnimationFrame: () => 0, cancelAnimationFrame() {} },
        document: { addEventListener() {} },
        Map,
        Set,
        Date,
    };
    vm.createContext(context);
    vm.runInContext(pageSource, context);

    const page = context.window.supportTicketPage({ labels: LABELS, showCounterpartPresence });
    page.counterpart = page.normalizeParticipant(counterpart);
    page.now = Date.parse('2026-10-18T12:00:00Z');
    page.isNearBottom = () => false;

    return page;
}

const owner = (overrides = {}) => ({
    ref: 'p_owner',
    role: 'user',
    name: 'Owner',
    presenceVisible: true,
    online: false,
    typing: false,
    onlineUntil: null,
    typingUntil: null,
    lastSeenAt: null,
    lastSeenAtHuman: null,
    lastSeenAtFull: null,
    siteLastActiveAtFull: null,
    ...overrides,
});

describe('support chat header counterpart status', () => {
    it('shows staff the owner\'s site activity under its own label when the owner has no chat presence', () => {
        const page = loadPage({ counterpart: owner({ siteLastActiveAtFull: '18.10.2026 12:00' }) });

        assert.equal(page.counterpartStatusText(), 'Saytda oxirgi faollik: 18.10.2026\u00a012:00');
        assert.equal(page.shouldShowCounterpartSubtitle(), true);
        assert.equal(page.hasCounterpartStatusDot(), false);
        assert.equal(page.counterpartShowsSiteActivity(), true);
    });

    it('keeps the chat last-seen label when the owner has chat presence', () => {
        const page = loadPage({ counterpart: owner({
            lastSeenAt: '2026-10-18T10:00:00Z',
            lastSeenAtFull: '18.10.2026 15:00',
            siteLastActiveAtFull: '18.10.2026 16:30',
        }) });

        assert.equal(page.counterpartStatusText(), 'Oxirgi faollik: 18.10.2026 15:00');
        assert.equal(page.counterpartShowsSiteActivity(), false);
    });

    it('keeps online ahead of any last activity', () => {
        const page = loadPage({ counterpart: owner({
            onlineUntil: '2026-10-18T12:01:00Z',
            siteLastActiveAtFull: '18.10.2026 16:30',
        }) });

        assert.equal(page.counterpartStatusText(), 'Onlayn');
        assert.equal(page.counterpartShowsSiteActivity(), false);
    });

    it('shows nothing when neither chat presence nor site activity exists', () => {
        const page = loadPage({ counterpart: owner() });

        assert.equal(page.counterpartStatusText(), '');
        assert.equal(page.shouldShowCounterpartSubtitle(), false);
    });

    it('never shows the ticket owner a status line for staff', () => {
        const page = loadPage({
            counterpart: owner({ role: 'admin', siteLastActiveAtFull: '18.10.2026 16:30' }),
            showCounterpartPresence: false,
        });

        assert.equal(page.counterpartStatusText(), '');
        assert.equal(page.counterpartShowsSiteActivity(), false);
    });

    it('treats a ticket without a counterpart as showing no site activity', () => {
        const page = loadPage({ counterpart: null });

        assert.doesNotThrow(() => page.counterpartShowsSiteActivity());
        assert.equal(page.counterpartShowsSiteActivity(), false);
        assert.equal(page.counterpartStatusText(), '');
    });

    it('switches to the chat last-seen label once a realtime presence update arrives', () => {
        const page = loadPage({ counterpart: owner({ siteLastActiveAtFull: '18.10.2026 09:00' }) });

        page.applyParticipantUpdated({ participant: owner({
            lastSeenAt: '2026-10-18T11:00:00Z',
            lastSeenAtFull: '18.10.2026 16:00',
        }) });

        assert.equal(page.counterpartStatusText(), 'Oxirgi faollik: 18.10.2026 16:00');
        assert.equal(page.counterpartShowsSiteActivity(), false);
    });
});

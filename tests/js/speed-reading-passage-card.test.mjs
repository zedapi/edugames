import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const copyStart = source.indexOf('const copyToClipboard =');
const copyEnd = source.indexOf('\n', copyStart);
const start = source.indexOf('window.speedReadingPassageCard = (config = {}) => ({');
const end = source.indexOf('\n});', start) + '\n});'.length;

assert.ok(start > 0 && end > start, 'speedReadingPassageCard was not found in app.js');

function loadCard(config = {}, clipboard = { writeText: async () => {} }) {
    const events = [];
    const context = {
        window: { dispatchEvent: (event) => events.push(event) },
        navigator: { clipboard },
        CustomEvent: class {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
            }
        },
    };
    vm.createContext(context);
    vm.runInContext(source.slice(copyStart, copyEnd) + '\n' + source.slice(start, end), context);

    const card = context.window.speedReadingPassageCard({
        passageKey: 'abc-123',
        deleteUrl: '/uz/games/speed-reading/abc-123',
        title: 'Kuzgi bog',
        linkCopiedMessage: 'Havola nusxalandi.',
        copyFailedMessage: 'Amalni bajarib bo\'lmadi.',
        ...config,
    });

    const focused = [];
    card.$refs = {
        firstMenuItem: { focus: () => focused.push('first') },
        menuTrigger: { focus: () => focused.push('trigger') },
    };
    card.$nextTick = (callback) => callback();

    return { card, events, focused };
}

describe('speedReadingPassageCard', () => {
    it('moves focus into the menu on open and back to the gear on close', () => {
        const { card, focused } = loadCard();

        card.toggleMenu();

        assert.equal(card.menuOpen, true);
        assert.equal(focused.join('|'), 'first');

        card.toggleMenu();

        assert.equal(card.menuOpen, false);
        assert.equal(focused.join('|'), 'first|trigger');
    });

    it('leaves focus alone when the menu closes on an outside click', () => {
        const { card, focused } = loadCard();

        card.openMenu();
        card.closeMenu();

        assert.equal(card.menuOpen, false);
        assert.equal(focused.join('|'), 'first');
    });

    // One modal serves every card, so the card has to name itself in the event.
    it('asks the page for the delete modal with its own url and title', () => {
        const { card, events } = loadCard();

        card.openMenu();
        card.requestDelete();

        assert.equal(card.menuOpen, false);
        assert.equal(events.length, 1);
        assert.equal(events[0].type, 'open-passage-delete');
        assert.deepEqual({ ...events[0].detail }, { url: '/uz/games/speed-reading/abc-123', title: 'Kuzgi bog' });
    });

    it('keys its menu id to the passage so two cards never share one', () => {
        assert.equal(loadCard().card.menuId, 'passage-card-menu-abc-123');
        assert.notEqual(loadCard({ passageKey: 'def-456' }).card.menuId, loadCard().card.menuId);
    });

    it('reports a copy the browser refused instead of claiming the link was copied', async () => {
        const { card, events } = loadCard({}, { writeText: async () => { throw new Error('denied'); } });

        card.openMenu();
        await card.copyLink('https://edugames.uz/uz/games/speed-reading/abc-123');

        assert.equal(events.length, 1);
        assert.equal(events[0].detail.type, 'danger');
        assert.equal(events[0].detail.message, 'Amalni bajarib bo\'lmadi.');
        assert.equal(card.menuOpen, false);
    });

    it('confirms a copy the browser accepted', async () => {
        const copied = [];
        const { card, events } = loadCard({}, { writeText: async (value) => copied.push(value) });

        await card.copyLink('https://edugames.uz/uz/games/speed-reading/abc-123');

        assert.equal(copied.join('|'), 'https://edugames.uz/uz/games/speed-reading/abc-123');
        assert.equal(events[0].detail.type, 'success');
        assert.equal(events[0].detail.message, 'Havola nusxalandi.');
    });
});

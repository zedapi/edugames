import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const pageSource = appSource.slice(
    appSource.indexOf('window.supportTicketPage = '),
    appSource.indexOf('\nwindow.supportAttachmentUpload = '),
);

class FakeElement {
    constructor(name) {
        this.name = name;
        this.children = [];
        this.focused = false;
    }

    contains(node) {
        return node === this || this.children.includes(node);
    }

    focus() {
        focusLog.push(this.name);
    }

    querySelector() {
        return { scrollIntoView() {} };
    }
}

class FakeTextarea extends FakeElement {
    constructor() {
        super('messageInput');
        this.selectionStart = 0;
        this.selectionEnd = 0;
    }

    setSelectionRange(start, end) {
        this.selectionStart = start;
        this.selectionEnd = end;
    }
}

let focusLog = [];

function loadPage(cannedReplies) {
    const context = {
        window: { addEventListener() {}, setTimeout, clearTimeout, requestAnimationFrame: () => 0, cancelAnimationFrame() {} },
        document: { addEventListener() {} },
        Map,
        Set,
        Date,
        Node: FakeElement,
        HTMLElement: FakeElement,
        HTMLTextAreaElement: FakeTextarea,
    };
    vm.createContext(context);
    vm.runInContext(pageSource, context);

    const page = context.window.supportTicketPage({ cannedReplies });
    const toggle = new FakeElement('cannedToggle');
    const panel = new FakeElement('cannedPanel');
    const option = new FakeElement('option');
    panel.children.push(option);
    page.$refs = {
        messageInput: new FakeTextarea(),
        cannedToggle: toggle,
        cannedPanel: panel,
        cannedSearch: new FakeElement('cannedSearch'),
        cannedList: new FakeElement('cannedList'),
    };
    page.$nextTick = (callback) => callback();
    page.handleComposerInput = () => {};
    page.closeMessageMenu = () => {};
    focusLog = [];

    return { page, option };
}

const key = (name) => ({ key: name, prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; } });

const REPLIES = [
    { id: 1, title: 'Mening oyinlarim', body: 'Chap menyuda turadi.\nIkkinchi qator' },
    { id: 2, title: 'Tolov', body: 'Tolov 24 soatda.' },
];

describe('support quick replies picker', () => {
    it('opens on the search field and moves through the list with wrapping arrow keys', () => {
        const { page } = loadPage(REPLIES);

        page.toggleCannedReplies();
        assert.equal(page.cannedRepliesOpen, true);
        assert.deepEqual(focusLog, ['cannedSearch']);

        page.handleCannedKeydown(key('ArrowUp'));
        assert.equal(page.cannedActiveIndex, 1);
        page.handleCannedKeydown(key('ArrowDown'));
        assert.equal(page.cannedActiveIndex, 0);
    });

    it('inserts the chosen body at the cursor without sending, and returns focus to the textarea', () => {
        const { page } = loadPage(REPLIES);
        page.draft = 'Salom! ';
        page.$refs.messageInput.selectionStart = 7;
        page.$refs.messageInput.selectionEnd = 7;

        page.toggleCannedReplies();
        page.handleCannedKeydown(key('ArrowDown'));
        page.handleCannedKeydown(key('Enter'));

        assert.equal(page.draft, 'Salom! Tolov 24 soatda.');
        assert.equal(page.cannedRepliesOpen, false);
        assert.equal(page.submitting, false);
        assert.equal(focusLog.at(-1), 'messageInput');
    });

    it('closes on Escape without letting it reach the window, and returns focus to the trigger', () => {
        const { page } = loadPage(REPLIES);

        page.toggleCannedReplies();
        const escape = key('Escape');
        page.handleCannedKeydown(escape);

        assert.equal(page.cannedRepliesOpen, false);
        assert.equal(escape.stopped, true);
        assert.equal(focusLog.at(-1), 'cannedToggle');
    });

    it('closes on an outside click but not on a click inside the panel', () => {
        const { page, option } = loadPage(REPLIES);

        page.toggleCannedReplies();
        page.handleWindowClick({ target: option });
        assert.equal(page.cannedRepliesOpen, true);

        page.handleWindowClick({ target: new FakeElement('elsewhere') });
        assert.equal(page.cannedRepliesOpen, false);
    });

    it('filters by title and body, and resolves an empty search to no results', () => {
        const { page } = loadPage(REPLIES);

        page.cannedQuery = 'menyu';
        assert.deepEqual(page.filteredCannedReplies().map((reply) => reply.id), [1]);

        page.cannedQuery = 'yoq narsa';
        assert.equal(page.filteredCannedReplies().length, 0);
        page.handleCannedKeydown(key('Enter'));
        assert.equal(page.draft, '');
        assert.equal(page.cannedReplyPreview(REPLIES[0]), 'Chap menyuda turadi.');
    });

    it('closes the emoji picker when the quick replies open, and the reverse', () => {
        const { page } = loadPage(REPLIES);

        page.emojiPickerOpen = true;
        page.toggleCannedReplies();
        assert.equal(page.emojiPickerOpen, false);

        page.toggleEmojiPicker();
        assert.equal(page.cannedRepliesOpen, false);
        assert.equal(page.emojiPickerOpen, true);
    });
});

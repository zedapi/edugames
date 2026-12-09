import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { it } from 'node:test';
import vm from 'node:vm';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const pageSource = appSource.slice(
    appSource.indexOf('const SUPPORT_LINK_PATTERN'),
    appSource.indexOf('\nwindow.supportAttachmentUpload = '),
);

const context = {
    window: {
        addEventListener() {},
        setTimeout,
        clearTimeout,
        requestAnimationFrame: () => 0,
        cancelAnimationFrame() {},
    },
    document: { addEventListener() {} },
    Map,
    Set,
    Date,
};
vm.createContext(context);
vm.runInContext(pageSource, context);

const page = context.window.supportTicketPage({});

it('renders safe Markdown supported by the support chat', () => {
    const html = page.messageHtml({
        message: '# Payment help\n\n**Please check** `card_status`.\n- First step\n- [Open support](https://edugames.uz/uz/support)\n\n> We are here to help.',
    });

    assert.match(html, /<h1>Payment help<\/h1>/);
    assert.match(html, /<strong>Please check<\/strong>/);
    assert.match(html, /<code>card_status<\/code>/);
    assert.match(html, /<ul><li>First step<\/li><li><a href="https:\/\/edugames\.uz\/uz\/support"/);
    assert.match(html, /<blockquote>We are here to help\.<\/blockquote>/);
});

it('escapes HTML and rejects unsafe Markdown links', () => {
    const html = page.messageHtml({
        message: '<script>alert(1)</script> [bad](javascript:alert(1))',
    });

    assert.doesNotMatch(html, /<script>/);
    assert.match(html, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
    assert.doesNotMatch(html, /href="javascript:/i);
});

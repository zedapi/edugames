import './base.css';
import './online.css';
import {bootData, csrfToken, h, revealActiveTab} from './dom.js';
import {avatar, emptyState, glyph, localizeTimes, onlineTranslator} from './online-kit.js';

const boot = bootData();
const t = onlineTranslator();
const mount = document.querySelector('[data-chess-blocks]');

localizeTimes(document);

async function call(method, url) {
    return fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest'},
    });
}

function mountBlocks() {
    const list = h('div', {class: 'chess-blocks__list'});
    const status = h('p', {class: 'chess-notice', hidden: true, role: 'status'});

    function say(text, kind) {
        status.hidden = !text;
        status.className = `chess-notice chess-notice--${kind}`;
        status.textContent = text;
    }

    function paint(blocked) {
        if (blocked.length === 0) {
            list.replaceChildren(emptyState('users', t('history.blocks_empty')));
            return;
        }
        list.replaceChildren(h('ul', {class: 'chess-rows'}, ...blocked.map((entry) => {
            const button = h('button', {type: 'button', class: 'chess-btn chess-btn--compact', 'aria-label': t('history.unblock_aria', {handle: entry.handle})}, glyph('user-minus'), t('history.unblock'));
            button.addEventListener('click', async () => {
                button.disabled = true;
                let ok = false;
                try {
                    const response = await call('DELETE', `${boot.urls.blocks}/${encodeURIComponent(entry.pid)}`);
                    ok = response.ok;
                } catch (error) {
                    ok = false;
                }
                if (!ok) {
                    button.disabled = false;
                    say(t('history.unblock_failed'), 'error');
                    return;
                }
                say(t('history.unblocked', {handle: entry.handle}), 'info');
                blocked = blocked.filter((item) => item.pid !== entry.pid);
                paint(blocked);
            });
            return h('li', {class: 'chess-row chess-row--block'}, avatar(entry.handle, false), h('span', {class: 'chess-row__name'}, entry.handle), button);
        })));
    }

    mount.replaceChildren(h('h2', {class: 'chess-section-title'}, t('history.blocks_title')), h('p', {class: 'chess-lobby__note'}, t('history.blocks_text')), status, list);
    list.append(emptyState('hourglass', t('history.blocks_loading')));

    call('GET', boot.urls.blocks)
        .then((response) => (response.ok ? response.json() : Promise.reject(new Error('failed'))))
        .then((body) => paint(body.blocked || []))
        .catch(() => {
            list.replaceChildren(emptyState('warning', t('history.blocks_failed')));
        });
}

if (mount) {
    mountBlocks();
}
revealActiveTab();

import {h, icon as baseIcon, readJson, translator} from './dom.js';
import {errorKey} from './online-logic.js';

export const onlineStrings = () => readJson('chess-strings').online || {};

export function onlineTranslator() {
    return translator(onlineStrings());
}

export function glyph(name, extraClass) {
    const holder = document.getElementById('chess-online-icons');
    const template = holder ? (holder.content || holder).querySelector(`[data-icon="${name}"]`) : null;
    if (!template) {
        return baseIcon(name, extraClass);
    }
    const clone = template.cloneNode(true);
    clone.removeAttribute('data-icon');
    clone.setAttribute('aria-hidden', 'true');
    clone.setAttribute('focusable', 'false');
    if (extraClass) {
        clone.classList.add(...extraClass.split(' '));
    }
    return clone;
}

export function localStore() {
    try {
        return window.localStorage;
    } catch (error) {
        return null;
    }
}

export function readStored(key, fallback) {
    const store = localStore();
    const value = store ? store.getItem(key) : null;
    return value === null ? fallback : value;
}

export function readVisible(key) {
    return readStored(key, '0') === '1';
}

export function writeStored(key, value) {
    const store = localStore();
    if (store) {
        store.setItem(key, String(value));
    }
}

export function createStatusBanner({t, boot, connection}) {
    const text = h('p', {class: 'chess-conn__text', role: 'status'});
    const actions = h('div', {class: 'chess-conn__actions'});
    const node = h('div', {class: 'chess-conn', hidden: true}, text, actions);

    function paint(status) {
        actions.replaceChildren();
        node.classList.remove('chess-conn--error');
        if (status === 'connected') {
            node.hidden = true;
            return;
        }
        node.hidden = false;
        if (status === 'connecting') {
            text.textContent = t('conn.connecting');
            return;
        }
        if (status === 'reconnecting') {
            text.textContent = t('conn.reconnecting');
            return;
        }
        node.classList.add('chess-conn--error');
        if (status === 'expired') {
            text.textContent = t('conn.expired');
            actions.append(h('a', {class: 'chess-btn chess-btn--primary', href: boot.urls.login}, glyph('login'), t('conn.sign_in')));
            return;
        }
        text.textContent = t('conn.unavailable');
        actions.append(
            h('button', {type: 'button', class: 'chess-btn', onClick: () => connection.retryNow()}, glyph('refresh'), t('conn.retry')),
            h('a', {class: 'chess-btn chess-btn--primary', href: boot.urls.bot}, glyph('robot'), t('conn.practise')),
        );
    }

    connection.onStatus(paint);
    document.body.append(node);
    return node;
}

export function refusalText(t, code) {
    return t(errorKey(code));
}

export function initialLetter(handle) {
    return Array.from(String(handle || '?'))[0].toUpperCase();
}

export function avatar(handle, you) {
    return h('span', {class: `chess-avatar${you ? ' chess-avatar--you' : ''}`, 'aria-hidden': 'true'}, initialLetter(handle));
}

function pad(value) {
    return String(value).padStart(2, '0');
}

export function whenText(timestampMs) {
    const date = new Date(timestampMs);
    return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}, ${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export function localizeTimes(root) {
    (root || document).querySelectorAll('time[data-chess-when]').forEach((node) => {
        const stamp = Date.parse(node.getAttribute('datetime'));
        if (!Number.isNaN(stamp)) {
            node.textContent = whenText(stamp);
        }
    });
}

export function emptyState(iconName, ...lines) {
    const body = h('div', {class: 'chess-empty__body'}, ...lines.map((line, index) => (typeof line === 'string' ? h('p', {class: index === 0 && lines.length > 1 ? 'chess-empty__title' : ''}, line) : line)));
    return h('div', {class: 'chess-empty'}, h('span', {class: 'chess-empty__tile'}, glyph(iconName)), body);
}

export function createMoveRows(container, t) {
    function render(sans, lastIndex) {
        container.replaceChildren();
        if (sans.length === 0) {
            container.append(h('p', {class: 'chess-moves__empty'}, t('shell.no_moves')));
            return;
        }
        const list = h('ol', {class: 'chess-rows-list'});
        for (let index = 0; index < sans.length; index += 2) {
            const cell = (at) => (at < sans.length ? h('span', {class: `chess-moves__m${at === lastIndex ? ' chess-moves__m--last' : ''}`}, sans[at]) : h('span', {'aria-hidden': 'true'}));
            list.append(h('li', {class: 'chess-rows-list__row', value: String(index / 2 + 1)}, h('span', {class: 'chess-moves__n'}, String(index / 2 + 1)), cell(index), cell(index + 1)));
        }
        container.append(list);
        container.scrollTop = container.scrollHeight;
    }
    return {render};
}

export function leagueName(t, key) {
    return t(`leagues.${key}`);
}

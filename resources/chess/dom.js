export function h(tag, attributes, ...children) {
    const node = document.createElement(tag);
    Object.entries(attributes || {}).forEach(([name, value]) => {
        if (value === false || value === null || value === undefined) {
            return;
        }
        if (name === 'class') {
            node.className = value;
        } else if (name.startsWith('on') && typeof value === 'function') {
            node.addEventListener(name.slice(2).toLowerCase(), value);
        } else if (value === true) {
            node.setAttribute(name, '');
        } else {
            node.setAttribute(name, value);
        }
    });
    children.flat().forEach((child) => {
        if (child === null || child === undefined || child === false) {
            return;
        }
        node.append(child.nodeType ? child : document.createTextNode(String(child)));
    });
    return node;
}

export function readJson(id) {
    const node = document.getElementById(id);
    return node ? JSON.parse(node.textContent) : {};
}

export function bootData() {
    return readJson('chess-boot');
}

export function learningStrings() {
    return readJson('chess-strings').learning || {};
}

export function lookup(strings, path) {
    return path.split('.').reduce((value, key) => (value === undefined || value === null ? undefined : value[key]), strings);
}

export function translator(strings) {
    return (path, replacements) => {
        const value = lookup(strings, path);
        if (typeof value !== 'string') {
            return '';
        }
        return Object.entries(replacements || {}).reduce((text, [key, replacement]) => text.split(`:${key}`).join(String(replacement)), value);
    };
}

export function icon(name, extraClass) {
    const holder = document.getElementById('chess-icons');
    const template = holder ? (holder.content || holder).querySelector(`[data-icon="${name}"]`) : null;
    if (!template) {
        return document.createComment('');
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

export function fillTemplate(url, id) {
    return String(url || '').replace('__ID__', encodeURIComponent(id));
}

export function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
}

export async function postJson(url, body) {
    return fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(body || {}),
    });
}

export function openDialog(dialog) {
    if (typeof dialog.showModal === 'function') {
        dialog.showModal();
    } else {
        dialog.setAttribute('open', '');
    }
}

export function closeDialog(dialog) {
    if (typeof dialog.close === 'function') {
        dialog.close();
    } else {
        dialog.removeAttribute('open');
    }
}

export function dialogIsOpen() {
    return document.querySelector('dialog[open]') !== null;
}

export function revealActiveTab(root = document) {
    const tab = root.querySelector('.chess-header .ui-tab.is-active');
    const rail = tab ? tab.parentElement : null;
    if (!rail) {
        return;
    }
    const place = () => {
        rail.scrollLeft = Math.max(0, tab.offsetLeft - (rail.clientWidth - tab.offsetWidth) / 2);
    };
    place();
    window.addEventListener('load', place, {once: true});
}

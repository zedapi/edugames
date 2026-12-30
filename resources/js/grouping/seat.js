import { ROUND } from './constants.js';

export function createSeat(host, { icon }) {
    let node = null;
    let shown = '';

    const press = ({ label, name = '', kind = 'main', symbol = null, run }) => {
        const button = document.createElement('button');
        const at = performance.now();

        button.type = 'button';
        button.className = `gg-button gg-button--${kind}`;
        if (name) button.dataset.do = name;
        if (symbol) button.append(icon(symbol));
        button.append(label);
        button.addEventListener('click', () => {
            if (performance.now() - at >= ROUND.pressGuardMs) run();
        });

        return button;
    };

    return {
        get shown() {
            return shown;
        },

        show(kind, { title = '', text = '', hint = '', symbol = null, actions = [], bare = false }) {
            const key = JSON.stringify([kind, title, text, actions.map(({ label }) => label)]);

            if (node?.dataset.key === key) return;

            const words = [];

            if (title) {
                const head = document.createElement('h2');

                head.textContent = title;
                words.push(head);
            }

            if (text) {
                const line = document.createElement('p');

                line.textContent = text;
                words.push(line);
            }

            if (hint) {
                const line = document.createElement('p');

                line.className = 'gg-panel__hint';
                line.textContent = hint;
                words.push(line);
            }

            const held = node?.contains(document.activeElement);
            const panel = document.createElement('div');

            panel.className = bare ? 'gg-panel gg-panel--bare' : 'gg-panel';
            if (symbol) panel.append(icon(symbol));
            panel.append(...words, ...actions.map(press));
            node?.remove();
            node = document.createElement('div');
            node.className = 'gg-seat';
            node.dataset.kind = kind;
            node.dataset.key = key;
            node.append(panel);
            host.append(node);
            shown = kind;
            if (held) (node.querySelector('button') ?? host.closest('.gg-board') ?? host).focus({ preventScroll: true });
        },

        focus(name = '') {
            (node?.querySelector(`[data-do="${name}"]`) ?? node?.querySelector('button'))?.focus({ preventScroll: true });
        },

        hide() {
            node?.remove();
            node = null;
            shown = '';
        },
    };
}

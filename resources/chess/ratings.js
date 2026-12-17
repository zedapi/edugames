import './base.css';
import './online.css';
import {revealActiveTab} from './dom.js';

const root = document.querySelector('[data-chess-page="ratings"]');

if (root) {
    const buttons = Array.from(root.querySelectorAll('[data-class-tab]'));
    const panels = Array.from(root.querySelectorAll('[data-class-panel]'));

    function select(name, focus) {
        buttons.forEach((button) => {
            const on = button.dataset.classTab === name;
            button.setAttribute('aria-selected', String(on));
            button.tabIndex = on ? 0 : -1;
            if (on && focus) {
                button.focus();
            }
        });
        panels.forEach((panel) => {
            panel.hidden = panel.dataset.classPanel !== name;
        });
    }

    buttons.forEach((button, index) => {
        button.addEventListener('click', () => select(button.dataset.classTab, false));
        button.addEventListener('keydown', (event) => {
            const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
            if (step !== 0) {
                event.preventDefault();
                select(buttons[(index + step + buttons.length) % buttons.length].dataset.classTab, true);
            }
        });
    });

    const initial = buttons.find((button) => button.getAttribute('aria-selected') === 'true');
    select(initial ? initial.dataset.classTab : 'blitz', false);
    revealActiveTab();
}

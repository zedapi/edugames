import '../css/game-projection-note.css';

const HIDE_AFTER_MS = 9000;

document.querySelectorAll('[data-game-projection-note]').forEach((note) => {
    const hide = () => {
        note.hidden = true;
    };

    note.querySelector('[data-game-projection-note-close]')?.addEventListener('click', hide);
    window.setTimeout(hide, HIDE_AFTER_MS);
});

export const SOUND_STORAGE_KEY = 'edugames:chess:sound';
export const SOUND_URL = '/assets/chess/sound/';
export const SOUND_NAMES = ['move', 'capture', 'check', 'end'];

const players = new Map();
let unlocked = false;

function storage() {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

export function isSoundEnabled() {
    const store = storage();
    return !store || store.getItem(SOUND_STORAGE_KEY) !== '0';
}

export function setSoundEnabled(on) {
    const store = storage();
    if (store) {
        store.setItem(SOUND_STORAGE_KEY, on ? '1' : '0');
    }
}

function unlock() {
    unlocked = true;
    ['pointerdown', 'keydown', 'touchend'].forEach((type) => document.removeEventListener(type, unlock, true));
}

export function armSound() {
    if (unlocked || typeof document === 'undefined') {
        return;
    }
    ['pointerdown', 'keydown', 'touchend'].forEach((type) => document.addEventListener(type, unlock, {capture: true, passive: true}));
}

export function soundForMove({captured = false, check = false, over = false}) {
    if (over) {
        return 'end';
    }
    if (check) {
        return 'check';
    }
    return captured ? 'capture' : 'move';
}

export function playSound(name) {
    if (!unlocked || !SOUND_NAMES.includes(name) || !isSoundEnabled() || typeof Audio === 'undefined') {
        return;
    }
    let player = players.get(name);
    if (!player) {
        player = new Audio(`${SOUND_URL}${name}.wav`);
        player.preload = 'auto';
        players.set(name, player);
    }
    try {
        player.currentTime = 0;
        const started = player.play();
        if (started && typeof started.catch === 'function') {
            started.catch(() => {});
        }
    } catch {
        return;
    }
}

armSound();

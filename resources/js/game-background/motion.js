export function motionAllowed() {
    return !window.matchMedia('(prefers-reduced-motion: reduce)').matches
        && document.documentElement.getAttribute('data-game-bg-motion') !== 'off';
}

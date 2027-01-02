const phone = window.matchMedia('(max-width: 640px)');
const tablet = window.matchMedia('(max-width: 1100px) and (max-aspect-ratio: 5/6)');
const low = window.matchMedia('(max-height: 480px)');

export function layoutOf() {
    if (phone.matches) {
        return 'phone';
    }

    if (tablet.matches) {
        return 'tablet';
    }

    return low.matches ? 'low' : 'wide';
}

export const isUpright = () => phone.matches || tablet.matches;
export const isSmall = () => isUpright() || low.matches;

export function scrollerOf(panel) {
    if (panel !== null && getComputedStyle(panel).overflowY === 'auto') {
        return panel.scrollHeight > panel.clientHeight + 1 ? panel : null;
    }

    const page = document.scrollingElement;

    return page.scrollHeight > page.clientHeight + 1 ? page : null;
}

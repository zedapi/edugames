const PRESSED = 'button, [role="button"], [role="switch"], input[type="button"], input[type="submit"]';

export function bindHoldGuard(page) {
    page.addEventListener('keydown', (event) => {
        if (! event.repeat || (event.key !== 'Enter' && event.key !== ' ')) {
            return;
        }

        if (event.target.matches?.(PRESSED) || (event.key === 'Enter' && event.target.matches?.('input[type="radio"]'))) {
            event.preventDefault();
        }
    }, true);
}

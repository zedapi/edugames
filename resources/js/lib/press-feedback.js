export function bindPressFeedback(root, selector) {
    root?.addEventListener('click', (event) => {
        const button = event.target.closest?.(selector);

        if (! button || button.disabled || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        button.animate(
            [
                { scale: 1, filter: 'brightness(1)' },
                { scale: 0.93, filter: 'brightness(0.94)', offset: 0.4 },
                { scale: 1, filter: 'brightness(1)' },
            ],
            { duration: 180, easing: 'ease-out' },
        );
    }, true);
}

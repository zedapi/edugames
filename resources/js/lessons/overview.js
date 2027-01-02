export function startOverview(panel, { frames, words, current, choose, closed }) {
    const grid = panel.querySelector('[data-tiles]');
    const slides = frames[0].parentElement;

    const tile = (frame, index) => {
        const button = document.createElement('button');
        const number = document.createElement('b');
        const title = document.createElement('span');
        const picture = document.createElement('img');
        button.type = 'button';
        picture.alt = '';
        picture.loading = 'lazy';
        picture.src = frame.querySelector('.ls-pic > img').src;
        number.textContent = index + 1;

        if (frame.dataset.kind === 'lock') {
            title.textContent = words.closed_slides;
        } else {
            title.append(...[...frame.querySelector('.ls-strip, .ls-title').childNodes].map((node) => node.cloneNode(true)));
        }

        button.append(picture, number, title);
        button.addEventListener('click', () => choose(index));

        return button;
    };

    const close = () => {
        if (panel.hidden) {
            return;
        }

        panel.hidden = true;
        slides.inert = false;
        closed();
    };

    return {
        isOpen: () => !panel.hidden,
        close,
        toggle: () => {
            if (!panel.hidden) {
                close();

                return;
            }

            if (grid.childElementCount === 0) {
                grid.append(...frames.map(tile));
            }

            [...grid.children].forEach((button, index) => {
                if (index === current()) {
                    button.setAttribute('aria-current', 'true');
                } else {
                    button.removeAttribute('aria-current');
                }
            });
            panel.hidden = false;
            slides.inert = true;
            grid.children[current()].focus();
        },
    };
}

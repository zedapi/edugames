export function startCards(slide, { say, changed, ended, reveal }) {
    const cards = [...slide.frame.querySelectorAll('[data-card]')];
    const isShut = (card) => card.classList.contains('ls-shut');
    const isDone = () => !cards.some(isShut);
    let last = null;

    const turn = (card, shut) => {
        card.classList.toggle('ls-shut', shut);
        card.setAttribute('aria-pressed', String(!shut));
        card.querySelector('.ls-back').setAttribute('aria-hidden', String(shut));
    };
    const press = (card) => {
        turn(card, !isShut(card));
        last = card;
        changed({});

        if (isShut(card)) {
            return;
        }

        say(['.ls-front', '.ls-back > b'].map((part) => card.querySelector(part).textContent.replace(/\s+/g, ' ').trim()).join(' '));

        if (isDone()) {
            ended(card.getBoundingClientRect());
        }
    };

    cards.forEach((card) => {
        card.disabled = false;
        card.querySelector('.ls-back').hidden = false;
        turn(card, true);
    });

    return {
        isDone,
        press,
        advance: () => {
            const card = cards.find(isShut);
            press(card);
            reveal(card);
        },
        undo: () => last && turn(last, !isShut(last)),
        finish: () => cards.forEach((card) => turn(card, false)),
    };
}

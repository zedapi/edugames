import { calm } from './scenes/stage.js';

const COUNT = 16;
const LASTS_MS = 900;
const COLOURS = ['#2340e6', '#ffc21a', '#0b6b3a', '#f0629a', '#7ea0ff'];
const STAR = 'M12 2l2.9 6.3 6.9.8-5.1 4.7 1.4 6.8L12 17.2 5.9 20.6l1.4-6.8L2.2 9.1l6.9-.8z';

const pieceOf = (index) => {
    const colour = COLOURS[index % COLOURS.length];

    if (index % 3 === 0) {
        const star = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        star.setAttribute('viewBox', '0 0 24 24');
        star.innerHTML = `<path d="${STAR}" fill="${colour}"/>`;

        return star;
    }

    const paper = document.createElement('i');
    paper.style.background = colour;

    return paper;
};

export function burst(slide, spot) {
    if (calm() || slide.querySelector('.ls-burst')) {
        return;
    }

    const room = slide.getBoundingClientRect();
    const size = Math.max(0.5, Math.min(1, room.width / 1200));
    const sky = document.createElement('div');
    sky.className = 'ls-burst';
    sky.setAttribute('aria-hidden', 'true');
    sky.style.left = `${spot.left + spot.width / 2 - room.left}px`;
    sky.style.top = `${spot.top + spot.height / 2 - room.top}px`;
    sky.append(...Array.from({ length: COUNT }, (_, index) => pieceOf(index)));
    slide.append(sky);

    [...sky.children].forEach((piece, index) => {
        const side = (index / (COUNT - 1)) * 2 - 1;
        const across = (side * 260 + Math.sin(index * 5.3) * 40) * size;
        const up = -(170 + Math.abs(Math.cos(index * 2.7)) * 150) * size;
        const turn = side * 300 + index * 40;
        piece.animate([
            { transform: 'translate(0, 0) scale(.3)', opacity: 1 },
            { transform: `translate(${across * 0.75}px, ${up}px) rotate(${turn * 0.6}deg) scale(1)`, opacity: 1, offset: 0.5, easing: 'ease-in' },
            { transform: `translate(${across}px, ${up * 0.35}px) rotate(${turn}deg) scale(.9)`, opacity: 0 },
        ], { duration: LASTS_MS, easing: 'cubic-bezier(.15,.7,.4,1)', fill: 'forwards' });
    });
    window.setTimeout(() => sky.remove(), LASTS_MS);
}

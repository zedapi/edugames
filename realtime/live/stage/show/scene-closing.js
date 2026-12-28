import { element, fillWho, flag, picture, symbol } from './show-parts.js';
import { CHARACTERS } from './show-state.js';

export function createClosing(root, parts) {
    const { part, writeFit, who, robot, rise, grow, move } = parts;
    const places = part('places');
    const month = part('month');
    part('goodbyeLineup').append(...CHARACTERS.map((key) => element('li', 'lineup-place', picture(key, 'lineup-picture'))));
    let drawn = '';

    function entry(key, className, ...rest) {
        const face = element('i', 'face');
        face.dataset.key = key;
        const name = element('p', 'who who--row');
        return { node: element('li', className, face, name, ...rest), name, key };
    }

    function build(closing, words) {
        const placed = [...(closing.finalist ? [[closing.finalist, words.second]] : []), ...closing.half.map((key) => [key, words.third])]
            .map(([key, label]) => entry(key, 'place', element('b', 'place-label', label)));
        const most = Math.max(...closing.month.map((row) => row.points));
        const rows = closing.month.map((row) => {
            const line = entry(row.key, 'month-row', element('b', 'month-points', String(row.points)));
            line.node.prepend(element('b', 'month-place', String(1 + closing.month.filter((other) => other.points > row.points).length)));
            flag(line.node, 'first', most > 0 && row.points === most);
            return line;
        });
        places.replaceChildren(...placed.map(({ node }) => node));
        month.replaceChildren(...rows.map(({ node }) => node));
        [...placed, ...rows].forEach(({ name, key }) => fillWho(name, key, words));
    }

    return function draw(state, words, { isFresh }) {
        const { closing, moment } = state;
        const { champion } = closing;
        part('crown').hidden = champion === null;
        part('goodbye').hidden = champion !== null;
        flag(root, 'crowned', champion !== null);
        writeFit('closing.month', words.month, 48, 34);
        const key = JSON.stringify([state.locale, closing]);
        if (key !== drawn) {
            build(closing, words);
            drawn = key;
        }
        if (champion) {
            writeFit('closing.champion', words.champion, 60, 40);
            who('champion', champion, words);
            robot('champion', champion);
        } else {
            writeFit('closing.thanks', words.thanks, 84, 52);
        }
        writeFit('closing.sideThanks', champion ? words.thanks : '', 46, 32);
        if (isFresh) {
            if (champion) {
                move(robot('champion', champion), [{ opacity: 0, transform: 'translateY(160px)' }, { opacity: 1, transform: 'none' }], { elapsed: moment, duration: 700 });
                grow(root.querySelector('.crown-cup'), { elapsed: moment, delay: 600 });
            }
            [...places.children, ...month.children].forEach((node, index) => rise(node, { elapsed: moment, delay: 300 + index * 70 }));
        }
    };
}

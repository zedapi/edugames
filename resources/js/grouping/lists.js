import { renderRich } from '../lib/render-rich.js';
import { cardPicture } from './deck.js';

export const make = (tag, name, text = '') => {
    const node = document.createElement(tag);

    node.className = name;
    node.textContent = text;

    return node;
};

function listPart(game, side, head, belongs, team = null) {
    const section = make('section', 'gg-list__group');
    const list = make('ul', 'gg-list__cards');
    const frees = team !== null && side.atEnd && game.phase === 'play' && ! side.batch;

    list.append(...[...side.cards].filter(([, card]) => belongs(card)).map(([id, { where }]) => {
        const item = game.elements.get(id);
        const row = make('li', 'gg-list__card');
        const text = make('span', '');
        const kind = { right: 'ok', back: 'bad', checking: 'wait' }[where];

        if (item.type === 'image' && ! item.lost) row.append(cardPicture(item, { small: true }));
        renderRich(text, item.name, { displayAuto: true });
        row.append(text);

        if (kind) {
            row.classList.add(`is-${kind}`);
            row.append(game.icon(kind), make('span', 'sr-only', { ok: game.labels.correct_state, bad: game.labels.incorrect_state, wait: game.labels.waiting }[kind]));
        }

        if (frees && where === 'placed') {
            const back = make('button', 'gg-list__back');

            back.type = 'button';
            back.title = game.labels.undo;
            back.setAttribute('aria-label', `${game.labels.undo}: ${item.name}`);
            back.append(game.icon('undo'));
            back.addEventListener('click', () => {
                game.takeBack(team, id);
                game.showList([...document.querySelectorAll('[data-gg-list] .gg-list__back')].indexOf(back));
            });
            row.append(back);
        }

        return row;
    }));
    section.append(head, ...(list.children.length ? [list] : []));

    return section;
}

function listGroup(game, side, team, group, index) {
    const head = make('h5', 'gg-list__name');
    const name = make('span', '');
    const number = make('b', '', String(index + 1));

    number.dataset.tone = game.boards[team].trays[index].node.dataset.tone;
    renderRich(name, String(group.name), { displayAuto: true });
    head.append(number, name);

    return listPart(game, side, head, (card) => card.group === String(group.key) && ! ['deck', 'held'].includes(card.where), team);
}

export function groupsOf(game) {
    return game.round.sides.flatMap((side, team) => [
        ...(game.boards.length > 1 ? [make('h4', 'gg-list__team', game.labels.team[team])] : []),
        ...game.groups.map((group, index) => listGroup(game, side, team, group, index)),
        ...(game.phase === 'over' && side.count('deck') > 0 ? [listPart(game, side, make('h5', 'gg-list__name', game.labels.not_placed), (card) => card.where === 'deck')] : []),
    ]);
}

export function printSheet(game) {
    const sheet = make('section', 'gg-print');
    const list = (name, items) => {
        const node = make('ul', name);

        node.append(...items.map((item) => {
            const row = make('li', '');
            const text = make('span', '');

            if (item.type === 'image' && ! item.lost) row.append(cardPicture(item, { small: true }));
            renderRich(text, String(item.name), { displayAuto: true });
            row.append(text);

            return row;
        }));

        return node;
    };

    sheet.append(make('h1', '', game.root.dataset.title), list('gg-print__groups', game.groups), list('gg-print__cards', [...game.elements.values()]));
    game.root.querySelector('.gg-print')?.remove();
    game.root.append(sheet);
}

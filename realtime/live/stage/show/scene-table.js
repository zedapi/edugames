import { element, fillNames, flag, symbol } from './show-parts.js';

const SLOTS = { q: 4, s: 2, f: 1 };

const face = (key, className = 'face') => {
    const node = element('i', className);
    node.dataset.key = key;
    return node;
};

const signed = (value) => (value > 0 ? `+${value}` : String(value).replace('-', '−'));

const isUndecided = ({ rows }) => rows.every((row) => row.played === rows.length - 1)
    && rows.some((row, index) => index > 0 && row.points === rows[index - 1].points && row.difference === rows[index - 1].difference);

export function createTable(root, parts) {
    const { part, write, writeFit, who, fill, rise } = parts;
    const holder = part('tables');
    let drawn = '';

    function groupTable(group, words) {
        const columns = ['difference', 'points'];
        const head = element('div', 'group-head', element('p', 'group-name', words.stages[group.name]), ...columns.map((column) => element('p', 'group-column', words[column])));
        const rows = group.rows.map((row, index) => {
            const name = element('p', 'who who--row');
            const node = element('div', 'group-row', element('b', 'group-place', String(index + 1)), face(row.key), name,
                ...columns.map((column) => element('p', `group-value group-value--${column}`, column === 'difference' ? signed(row[column]) : String(row[column]))));
            flag(node, 'through', row.through);
            return { node, name, key: row.key };
        });
        const node = element('section', 'group', head, ...rows.map((row) => row.node));
        return { node, names: rows };
    }

    function gameBox(stage, game, next) {
        const names = [];
        const rows = ['left', 'right'].map((side, index) => {
            if (!game) {
                return element('div', 'game-row game-row--open', element('i', 'face face--open', '?'));
            }
            const name = element('p', 'who who--row');
            names.push({ name, key: game[side] });
            const node = element('div', 'game-row', face(game[side]), name, element('b', 'game-score', game.scores ? String(game.scores[index]) : ''));
            flag(node, 'place', game.winner === null ? 'open' : game.winner === side ? 'won' : 'lost');
            return node;
        });
        const node = element('div', 'game', ...rows);
        flag(node, 'now', Boolean(game && next && game.scores === null && game.stage === next.stage && game.left === next.left && game.right === next.right));
        if (stage === 'f' && game?.winner) {
            node.append(symbol('cup', 'game-cup', 76));
        }
        return { node, names };
    }

    function tree(table, words) {
        const stages = table.games.some((game) => game.stage === 'q') ? ['q', 's', 'f'] : ['s', 'f'];
        const names = [];
        const columns = stages.map((stage) => {
            const games = table.games.filter((game) => game.stage === stage);
            const boxes = Array.from({ length: SLOTS[stage] }, (_, index) => gameBox(stage, games[index], table.next));
            names.push(...boxes.flatMap((box) => box.names));
            const column = element('section', 'tree-column', element('p', 'tree-name', words.stages[stage]), element('div', 'tree-games', ...boxes.map((box) => box.node)));
            column.dataset.stage = stage;
            return column;
        });
        const node = element('div', 'tree', ...columns);
        node.dataset.columns = String(stages.length);
        return { node, names };
    }

    function build(table, words) {
        const hasGames = table.games.length > 0;
        const groups = table.groups.map((group) => groupTable(group, words));
        const pieces = [];
        if (groups.length > 0) {
            const isNoted = table.groups.some(isUndecided);
            const notes = table.groups.map((group) => element('p', 'group-note', isUndecided(group) ? words.levelNote : ''));
            pieces.push(element('div', 'groups', ...groups.map((group) => group.node), ...(isNoted ? notes : [])));
        }
        const knockout = hasGames ? tree(table, words) : null;
        if (knockout) {
            pieces.push(knockout.node);
        }
        flag(holder, 'layout', groups.length === 0 ? 'tree' : hasGames ? 'both' : 'groups');
        holder.replaceChildren(...pieces);
        fillNames(groups.flatMap((group) => group.names), words);
        fillNames(knockout ? knockout.names : [], words);
    }

    return function draw(state, words, { isFresh }) {
        const { table, moment, length } = state;
        const key = JSON.stringify([state.locale, table]);
        if (key !== drawn) {
            build(table, words);
            drawn = key;
        }
        part('next').hidden = table.next === null;
        if (table.next) {
            writeFit('next.label', words.next, 44, 32);
            write('next.stage', words.stages[table.next.stage]);
            for (const side of ['left', 'right']) {
                const slot = `next${side === 'left' ? 'Left' : 'Right'}`;
                flag(root.querySelector(`[data-face="${slot}"]`), 'key', table.next[side]);
                who(slot, table.next[side], words);
            }
        }
        fill('table', 1 - moment / length);
        if (isFresh) {
            [...holder.children].forEach((node, index) => rise(node, { elapsed: moment, delay: index * 120 }));
        }
    };
}

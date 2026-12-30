import { renderRich } from '../lib/render-rich.js';
import { ChipShelf } from './chips.js';
import { CHIP_GAP, DRAG, ROUND, TONES } from './constants.js';
import { cardPicture, createDeck } from './deck.js';
import { createDrag } from './drag.js';
import { planCard } from './layout.js';
import { createSeat } from './seat.js';
import { fitNames, hasFormula, measured } from './text.js';

const bold = measured(700);

export const calm = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const make = (tag, name, ...children) => {
    const node = document.createElement(tag);

    node.className = name;
    node.append(...children);

    return node;
};

const put = (node, { x, y, width, height }) => Object.assign(node.style, {
    left: `${x}px`, top: `${y}px`, width: `${width}px`, ...(height ? { height: `${height}px` } : {}),
});

const middle = (rect) => [rect.left + rect.width / 2, rect.top + rect.height / 2];

const shapeOf = ({ width, height }) => {
    if (height < 104) return width < 230 && height > 60 ? 'tiny' : 'low';

    return width < 230 ? 'narrow' : 'roomy';
};

const nameBox = ({ width, height }, shape) => {
    const line = 18.5;
    const max = Math.max(16, Math.min(28, Math.round(width * 0.062)));

    if (shape === 'tiny') return { width: width - 24, most: Math.max(1, Math.min(2, Math.floor((height - 30) / line))), max: 16 };
    if (shape === 'low') return { width: width - (width < 200 ? 61 : 74), most: Math.max(1, Math.min(2, Math.floor((height - 18) / line))), max: Math.min(max, 20) };

    return { width: width - (shape === 'narrow' ? 34 : 86), most: height >= 180 ? 4 : 2, max };
};

export function createBoard({ team, teams, groups, language, element, labels, icon, side, hooks }) {
    const host = make('section', 'gg-board is-idle');
    const pile = make('div', 'gg-pile');
    const streak = make('span', 'gg-streak');
    const place = make('div', 'gg-deck', pile, streak);
    const later = make('button', 'gg-tool', labels.later);
    const undo = make('button', 'gg-tool', icon('undo'), make('span', '', labels.undo));
    const tools = make('div', 'gg-tools', undo, later);
    const seat = createSeat(place, { icon });
    const moves = new Map();
    let flags = [];
    let epoch = 0;

    host.tabIndex = -1;
    host.dataset.team = String(team + 1);
    host.setAttribute('aria-label', teams > 1 ? labels.team[team] : labels.board);
    host.setAttribute('aria-description', labels.hint);
    later.type = 'button';
    undo.type = 'button';
    undo.title = labels.undo;
    undo.setAttribute('aria-label', labels.undo);
    streak.hidden = true;
    [[later, hooks.later], [undo, hooks.undo]].forEach(([tool, run]) => tool.addEventListener('click', (event) => {
        run();
        if (event.detail > 0) host.focus({ preventScroll: true });
    }));

    const trays = groups.map((group, index) => {
        const chips = make('span', 'gg-tray__chips');
        const name = make('span', 'gg-tray__name');
        const count = make('span', 'gg-tray__count', '0');
        const node = make('button', 'gg-tray', chips, make('span', 'gg-tray__head', name, count));
        const more = make('span', 'gg-chip gg-chip--more');
        const tray = { node, name, count, chips, more, group, picture: null, pressed: false };

        node.type = 'button';
        name.lang = language;
        node.dataset.tone = TONES.includes(group.color) ? group.color : TONES[index % TONES.length];
        node.addEventListener('pointerdown', () => {
            tray.pressed = true;
        });
        node.addEventListener('click', (event) => {
            const own = event.detail === 0 || tray.pressed;

            tray.pressed = false;
            if (own) hooks.tray(index, event.timeStamp);
        });

        if (group.background_url) {
            tray.picture = make('img', 'gg-tray__pic');
            tray.picture.alt = '';
            tray.picture.draggable = false;
            tray.picture.addEventListener('error', () => {
                tray.picture?.remove();
                tray.picture = null;
                node.classList.remove('has-pic');
            }, { once: true });
            node.classList.add('has-pic');
            node.prepend(tray.picture);
        }

        return tray;
    });

    const drag = createDrag({
        allows: (id) => hooks.allows(id),
        rects: () => trays.map(({ node }) => node.getBoundingClientRect()),
        onHold: (id) => {
            pile.classList.add('is-lifted');
            host.classList.add('is-lifted');
            hooks.hold(id);
        },
        onAim: (aimed) => trays.forEach(({ node }, index) => node.classList.toggle('is-aim', index === aimed)),
        onDrop: ({ node, target, at }) => {
            pile.classList.remove('is-lifted');
            host.classList.remove('is-lifted');
            if (! hooks.drop(target, at)) node.style.transform = '';
        },
    });
    const deck = createDeck({ pile, element, labels, icon, drag, onRead: hooks.read });

    host.addEventListener('pointerdown', (event) => {
        if (drag.id === null) return;

        event.stopPropagation();
        drag.cancel();
    }, true);

    const label = (tray, index) => tray.node.setAttribute('aria-label', `${index + 1}. ${tray.group.name} (${tray.count.dataset.count ?? 0})`);

    const recount = (tray) => {
        const count = tray.chips.querySelectorAll('.gg-chip:not(.gg-chip--more, .is-coming)').length;

        if (Number(tray.count.dataset.count ?? 0) === count) return;

        tray.count.dataset.count = String(count);
        showFlag(tray);
        label(tray, trays.indexOf(tray));
        if (! calm()) tray.count.animate([{ scale: 1.25 }, { scale: 1 }], { duration: 180 });
    };

    const showFlag = (tray) => {
        const waiting = [...moves.values()].some((move) => move.tray === tray && move.waits && ! seen(move.chip));
        const flag = flags.filter((item) => item.tray === tray).at(-1)?.kind ?? (waiting ? 'wait' : '');

        tray.count.dataset.sign = flag;
        tray.count.replaceChildren(flag ? icon(flag) : tray.count.dataset.count ?? '0');
    };

    const flag = (tray, kind, ms) => {
        const item = { tray, kind };

        flags.push(item);
        showFlag(tray);
        window.setTimeout(() => {
            flags = flags.filter((other) => other !== item);
            showFlag(tray);
        }, ms);
    };

    const seen = (chip) => chip.offsetParent !== null && chip.offsetWidth > 0;

    const spread = (tray) => {
        const { more, shelf } = tray;

        shelf.placed.forEach(({ row, x }, chip) => {
            chip.hidden = false;
            chip.style.translate = `${x}px ${-row * (tray.line + CHIP_GAP)}px`;
            chip.style.zIndex = String((shelf.rows - row) * shelf.width - x);
        });
        shelf.hidden.forEach(([chip]) => {
            chip.hidden = true;
        });
        more.hidden = ! shelf.marked;
        more.textContent = `+${shelf.hidden.length}`;
    };

    const arrange = (tray) => {
        const { chips, more } = tray;
        const all = [...chips.querySelectorAll('[data-id]')];

        [...all, more].forEach((chip) => {
            chip.hidden = false;
        });
        more.textContent = '+88';

        const widths = all.map((chip) => chip.offsetWidth);

        tray.line = Math.max(more.offsetHeight, ...all.map((chip) => chip.offsetHeight));
        tray.shelf = new ChipShelf({ width: chips.clientWidth, height: chips.clientHeight, line: tray.line, gap: CHIP_GAP, marker: more.offsetWidth });
        all.forEach((chip, index) => tray.shelf.add(chip, widths[index]));
        spread(tray);
    };

    const lay = (tray, chip) => {
        tray.chips.append(chip);

        if (chip.offsetHeight > tray.line) {
            arrange(tray);

            return;
        }

        tray.shelf.add(chip, chip.offsetWidth);
        spread(tray);
    };

    const settle = (chip) => {
        const tray = trays.find(({ chips }) => chips.contains(chip));
        const spot = tray?.shelf.placed.get(chip);

        if (spot && Math.abs(spot.width - chip.offsetWidth) > 1) arrange(tray);
    };

    const lift = (tray, chip) => {
        chip.remove();
        arrange(tray);
    };

    const makeChip = (id) => {
        const item = element(id);
        const chip = make('span', 'gg-chip is-coming');

        chip.dataset.id = String(id);

        if (item.type === 'image' && item.image_url && ! item.lost) {
            const picture = cardPicture(item, { small: true });

            picture.addEventListener('error', () => {
                picture.remove();
                if (! item.text) chip.append(make('span', '', item.name));
            }, { once: true });
            chip.append(picture);
        }

        if (item.text || ! chip.firstChild) {
            const text = make('span', '');

            renderRich(text, item.text || item.name, { displayAuto: true });
            chip.append(text);
            if (hasFormula(item.text)) new ResizeObserver(() => settle(chip)).observe(text);
        }

        return chip;
    };

    const sign = (chip, kind) => {
        chip.querySelector('.gg-sign')?.remove();
        chip.classList.remove('is-ok', 'is-bad', 'is-wait');

        if (kind) {
            chip.classList.add(`is-${kind}`);
            chip.append(make('i', 'gg-sign', icon(kind)));
        }
    };

    const fly = (node, chip, tray) => new Promise((done) => {
        if (calm() || ! node) {
            node?.remove();
            done();

            return;
        }

        const home = pile.getBoundingClientRect();
        const spot = seen(chip) ? chip : tray.count;
        const goal = spot.getBoundingClientRect();
        const [x, y] = middle(goal);
        const style = getComputedStyle(node);
        const [ox, oy] = style.transformOrigin.split(' ').map(parseFloat);
        const scale = Math.max(0.12, Math.min(0.5, goal.width / node.offsetWidth));
        const dx = x - home.left - node.offsetLeft - ox - scale * (node.offsetWidth / 2 - ox);
        const dy = y - home.top - node.offsetTop - oy - scale * (node.offsetHeight / 2 - oy);
        const flight = node.animate([
            { transform: style.transform === 'none' ? 'translate3d(0, 0, 0)' : style.transform, opacity: 1 },
            { opacity: 1, offset: 0.7 },
            { transform: `translate3d(${dx}px, ${dy}px, 0) scale(${scale})`, opacity: 0.25 },
        ], { duration: DRAG.flyMs, easing: 'cubic-bezier(.25,.8,.4,1)', fill: 'forwards' });

        node.classList.add('is-flying');
        node.inert = true;
        flight.finished.catch(() => {}).then(() => {
            node.remove();
            done();
        });
    });

    const flyBack = (chip, tray) => {
        const shown = seen(chip);
        const from = (shown ? chip : tray.count).getBoundingClientRect();
        const to = pile.getBoundingClientRect();
        const board = host.getBoundingClientRect();
        const card = chip.cloneNode(true);
        const ghost = make('span', 'gg-ghost', card);

        lift(tray, chip);
        recount(tray);

        if (calm()) return Promise.resolve();

        card.hidden = false;
        card.style.translate = 'none';
        put(ghost, { x: from.left - board.left, y: from.top - board.top, width: tray.node.offsetWidth, height: from.height });
        host.append(ghost);

        const [x, y] = middle(from);

        if (shown) card.style.width = `${from.width}px`;
        else ghost.style.left = `${Math.max(0, Math.min(board.width - card.offsetWidth, x - board.left - card.offsetWidth / 2))}px`;

        const [tx] = middle(to);

        return ghost.animate([
            { transform: 'none', opacity: 1 },
            { transform: `translate(${tx - x}px, ${to.top + to.height * 0.72 - y}px)`, opacity: 0.4 },
        ], { duration: 260, easing: 'ease-in-out' }).finished.catch(() => {}).then(() => ghost.remove());
    };

    const board = {
        host, tools, later, undo, seat, drag, trays,

        apply(plan, order) {
            const card = planCard(plan.deck, hooks.longest);
            const wanted = [...order.before.map((index) => trays[index].node), place, ...(teams > 1 ? [tools] : []), ...order.after.map((index) => trays[index].node)];

            if (wanted.some((node, index) => host.children[index] !== node)) host.replaceChildren(...wanted);

            const boxes = plan.trays.map((box) => nameBox(box, shapeOf(box)));
            const names = fitNames({ names: groups.map(({ name }) => name), boxes, measure: bold });
            const ratio = window.devicePixelRatio || 1;

            trays.forEach((tray, index) => {
                const box = plan.trays[index];
                const { text, size, lines, split } = names[index];
                const line = size * 1.15;

                put(tray.node, box);
                tray.node.dataset.shape = shapeOf(box);
                tray.name.style.fontSize = `${size}px`;
                tray.name.style.webkitLineClamp = String(boxes[index].most);
                tray.name.classList.toggle('is-split', split);
                renderRich(tray.name, text, { displayAuto: true });
                if (tray.name.scrollHeight > tray.name.offsetHeight + line / 2) tray.name.classList.remove('is-split');
                tray.node.style.setProperty('--head', `${Math.max(46, Math.ceil(split ? tray.name.offsetHeight : lines * line) + 16)}px`);
                label(tray, index);

                if (tray.picture) {
                    const need = Math.max(box.width, (box.height * 4) / 3) * 0.8 * Math.min(1.5, ratio) / ratio;

                    tray.picture.sizes = `${Math.round(need)}px`;

                    if (! tray.picture.src) {
                        if (tray.group.background_srcset) tray.picture.srcset = String(tray.group.background_srcset);
                        tray.picture.src = String(tray.group.background_url);
                    }
                }
            });
            put(place, plan.deck);
            put(tools, plan.tools);
            place.style.setProperty('--card-top', `${card.y}px`);
            put(pile, card);
            deck.resize(card);
            trays.forEach(arrange);
        },

        begin() {
            epoch += 1;
            moves.clear();
            flags = [];
            deck.clear();
            trays.forEach((tray) => {
                tray.chips.replaceChildren(tray.more);
                arrange(tray);
                recount(tray);
                showFlag(tray);
            });
            host.querySelectorAll('.gg-ghost').forEach((ghost) => ghost.remove());
            board.streak(0);
            board.deal();
        },

        deal() {
            const { deck: ids, held } = side();

            deck.show(held === null ? ids : [held, ...ids]);
            board.refresh();
        },

        refresh() {
            const now = side();

            later.style.visibility = now.deck.length + (now.held === null ? 0 : 1) > 1 && ! now.closed && ! host.classList.contains('is-idle') ? '' : 'hidden';
            undo.hidden = ! now.atEnd;
            undo.style.visibility = now.lastPlaced !== null && ! now.closed && ! now.batch ? '' : 'hidden';
            if ([later, undo].some((tool) => tool.style.visibility === 'hidden' && tool === document.activeElement)) host.focus({ preventScroll: true });
        },

        send(move, index) {
            const tray = trays[index];
            const node = deck.release(move.element_id);
            const chip = makeChip(move.element_id);
            const mine = epoch;

            lay(tray, chip);

            const entry = { ...move, chip, tray, waits: false };

            entry.landed = fly(node, chip, tray).then(() => {
                if (mine !== epoch) return;

                chip.classList.remove('is-coming');
                recount(tray);
                if (! calm() && seen(chip)) chip.animate([{ scale: 1.15 }, { scale: 1 }], { duration: 160, easing: 'ease-out' });
            });
            moves.set(move.seq, entry);
            board.deal();
        },

        reveal(ids) {
            trays.forEach((tray) => {
                const wrong = [...tray.chips.querySelectorAll('[data-id]')].filter((chip) => ids.includes(Number(chip.dataset.id)));

                if (! wrong.some((chip) => chip.hidden)) return;

                tray.chips.append(...wrong);
                arrange(tray);
            });
        },

        judge({ move, id, correct }, { closed, stays, quiet }) {
            const entry = moves.get(move.seq);
            const mine = epoch;
            const badMs = stays ? ROUND.readMs : ROUND.badMs;

            if (! entry) return;

            moves.delete(move.seq);
            void entry.landed.then(() => {
                if (mine !== epoch) return;

                const { chip, tray } = entry;
                const shown = seen(chip);

                sign(chip, correct ? 'ok' : 'bad');
                if (! shown && ! (correct && quiet && tray.chips.querySelector('.is-bad'))) flag(tray, correct ? 'ok' : 'bad', correct ? ROUND.okMs : badMs);
                if (! correct || ! quiet) hooks.cue(correct, shown ? chip : tray.count);

                if (correct) {
                    if (! stays) window.setTimeout(() => host.classList.contains('is-ended') || sign(chip, ''), ROUND.okMs);

                    return;
                }

                if (! calm()) {
                    tray.node.animate([{ transform: 'translateX(-5px)' }, { transform: 'translateX(5px)' }, { transform: 'none' }], { duration: ROUND.shakeMs });
                }

                if (closed) return;

                window.setTimeout(async () => {
                    if (mine !== epoch || side().closed) return;

                    await flyBack(chip, tray);
                    if (mine === epoch) hooks.returned(id);
                }, badMs);
            });
        },

        recall(id) {
            for (const [seq, { element_id: placed, chip, tray }] of moves) {
                if (placed !== id) continue;

                moves.delete(seq);
                lift(tray, chip);
                recount(tray);
            }

            board.deal();
        },

        waits(isWaiting) {
            const touched = new Set();

            moves.forEach((move) => {
                const waits = isWaiting(move);

                if (move.waits === waits) return;

                move.waits = waits;
                sign(move.chip, waits ? 'wait' : '');
                touched.add(move.tray);
            });
            touched.forEach(showFlag);
        },

        streak(count) {
            const shown = count >= ROUND.streakFrom;

            streak.hidden = ! shown;
            if (! shown) return;

            streak.textContent = labels.streak.replace(':count', String(count));
            if (! calm()) streak.animate([{ scale: 0.8 }, { scale: 1 }], { duration: 180, easing: 'ease-out' });
        },

        end() {
            const now = side();

            host.classList.add('is-ended');
            moves.clear();
            trays.forEach((tray) => {
                tray.chips.querySelectorAll('.gg-chip[data-id]').forEach((chip) => {
                    const { where } = now.cards.get(Number(chip.dataset.id));

                    if (where === 'right') sign(chip, 'ok');
                });
                showFlag(tray);
                arrange(tray);
            });
            streak.hidden = true;
            board.refresh();
        },
    };

    return board;
}

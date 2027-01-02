import { lettersIn, writeIn } from './fraction.js';
import { boxOf, markupOf, PIECES, reachOf, RESIZED, touchOf } from './shapes.js';
import { phrase, walkThrough } from './support.js';

const NS = 'http://www.w3.org/2000/svg';
const MOVE_MS = 450;
const APART_MS = 40;
const WAVE_MS = 400;
const GONE_MS = 220;
const WRONG_MS = 600;
const DRAG_PX = 8;
const MARGIN = 10;
const NARROW_PX = 520;
const EASE = 'cubic-bezier(.3,.8,.3,1)';

const still = window.matchMedia('(prefers-reduced-motion: reduce)');

export const calm = () => still.matches;

const element = (name, className) => {
    const node = document.createElementNS(NS, name);
    node.setAttribute('class', className);

    return node;
};
const transformOf = ({ x, y, turn }, scale = 1) => `translate(${x.toFixed(2)}px, ${y.toFixed(2)}px) scale(${scale.toFixed(4)})${turn === undefined ? '' : ` rotate(${turn.toFixed(2)}deg)`}`;
const angleOf = ({ x, y }, point) => (Math.atan2(point.y - y, point.x - x) * 180) / Math.PI;
const inside = ([left, top, right, bottom], { x, y }) => x >= left && x <= right && y >= top && y <= bottom;
const area = ([left, top, right, bottom]) => (right - left) * (bottom - top);

const around = (boxes) => [0, 1, 2, 3].map((side) => (side < 2 ? Math.min : Math.max)(...boxes.map((box) => box[side])));
const sizeOf = ([left, top, right, bottom]) => [right - left, bottom - top];

function looksOf({ x, y, turn, gear, slide, joined, press, grab, along, zone, aside, name, from, via, enter, swell, ...look }) {
    return JSON.stringify(RESIZED.includes(look.shape) ? { ...look, w: 0, h: 0 } : look);
}

export function createStage(host, tool, scene, { words, act = null, choose = false }) {
    const canvas = document.createElement('div');
    const svg = element('svg', 'sc-view');
    const row = document.createElement('div');
    const nodes = new Map();
    let shown = null;
    let drawn = null;
    let timer = 0;
    let hold = null;
    let dropped = false;
    let states = null;
    const frames = new Map();

    canvas.className = 'sc-canvas';
    row.className = 'sc-choices';
    svg.setAttribute('aria-hidden', String(act === null));
    canvas.append(svg);
    host.append(canvas);

    if (choose) {
        host.append(row);
    }

    const everyState = () => {
        states ??= walkThrough(tool, scene);

        return states;
    };

    const frameOf = (narrow) => {
        if (!frames.has(narrow)) {
            const views = everyState().map((state) => tool.view(scene, state, narrow, words));
            const [left, top, right, bottom] = around(views.flatMap(({ parts }) => parts.map(reachOf)));
            const { width } = views[0];
            frames.set(narrow, narrow ? [0, top - MARGIN, width, bottom + MARGIN] : [left - MARGIN, top - MARGIN, right + MARGIN, bottom + MARGIN]);
        }

        return frames.get(narrow);
    };

    const scaleOf = (narrow) => {
        const [width, height] = sizeOf(frameOf(narrow));

        return Math.min(canvas.clientWidth / width, canvas.clientHeight / height);
    };

    const isNarrow = () => {
        if (canvas.clientWidth >= NARROW_PX) {
            return false;
        }

        if (getComputedStyle(host).getPropertyValue('--sc-bound').trim() !== '1') {
            return true;
        }

        return scaleOf(true) >= scaleOf(false);
    };

    const textOf = (part) => (part.word ? { ...part, text: phrase(words, ...[part.word].flat()) } : part);

    const dress = (record) => {
        const { g, body, part } = record;
        const looks = looksOf(part);

        if (record.looks !== looks) {
            record.looks = looks;
            record.size = part.w;
            body.innerHTML = markupOf(textOf(part));
        }

        const pressed = act !== null && part.press !== undefined;
        const taken = act !== null && (pressed || part.grab !== undefined);
        g.classList.toggle('sc-press', taken);
        g.classList.toggle('sc-grab', act !== null && part.grab !== undefined);

        if (taken && part.shape !== 'wedge') {
            const [left, top, right, bottom] = touchOf({ ...part, x: 0, y: 0 });
            record.ground ??= g.insertBefore(element('rect', 'sc-ground'), body);
            record.ring ??= g.appendChild(element('rect', 'sc-ring'));
            [[record.ground, 0], [record.ring, 3]].forEach(([rect, air]) => Object.entries({ x: left + air, y: top + air, width: right - left - air * 2, height: bottom - top - air * 2, rx: Math.min(24, (bottom - top) / 2) }).forEach(([name, value]) => rect.setAttribute(name, value)));
        } else {
            record.ground?.remove();
            record.ring?.remove();
            record.ground = record.ring = undefined;
        }

        if (pressed && !part.aside) {
            g.setAttribute('role', 'button');
            g.setAttribute('tabindex', '0');
            g.setAttribute('aria-label', phrase(words, ...part.name));
        } else {
            ['role', 'tabindex', 'aria-label'].forEach((name) => g.removeAttribute(name));
        }
    };

    const place = (record) => {
        const scale = record.part.w / record.size;
        const transform = transformOf(record.part, RESIZED.includes(record.part.shape) ? scale : 1);
        const moved = record.transform !== undefined && record.transform !== transform;
        record.transform = transform;
        record.g.style.transform = transform;

        return moved;
    };

    const travel = (record, delay, before) => {
        const { g, part } = record;
        const near = before && part.via && Math.hypot(part.via[0].x - before.x, part.via[0].y - before.y) < 2;

        if (near) {
            g.animate(part.via.map((point) => ({ transform: transformOf(point), offset: point.offset })), { duration: MOVE_MS, easing: EASE, delay, fill: 'backwards' });
        } else if (!before && part.from) {
            g.animate([{ transform: transformOf(part.from, 1) }, { transform: record.transform }], { duration: MOVE_MS, easing: EASE, delay, fill: 'backwards' });
        }
    };

    const land = (record, delay) => record.body.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.08)' }, { transform: 'scale(1)' }], { duration: 180, delay });

    const paintRow = (choices, buttons) => {
        const wanted = [...choices, ...buttons];

        while (row.childElementCount > wanted.length) {
            row.lastElementChild.remove();
        }

        wanted.forEach(({ text, word }, index) => {
            const button = row.children[index] ?? row.appendChild(document.createElement('button'));
            button.type = 'button';
            button.className = `sc-choice${index >= choices.length ? ' sc-command' : ''}`;
            writeIn(button, word ? phrase(words, ...[word].flat()) : String(text));
        });
        row.classList.toggle('sc-many', wanted.length > 4);
        const longest = Math.max(0, ...[...row.children].map(({ textContent }) => lettersIn(textContent)));
        row.classList.toggle('sc-snug', longest > 6);
        row.classList.toggle('sc-wordy', longest > 8);
        row.classList.toggle('sc-long', longest > 13);
        row.classList.toggle('sc-none', wanted.length === 0);
    };

    const draw = (instant) => {
        const narrow = isNarrow();
        const fresh = drawn === null || drawn.narrow !== narrow;
        const view = tool.view(scene, shown.state, narrow, words);
        const quiet = instant || fresh || calm();
        const keys = new Set(view.parts.map(({ key }) => key));
        const moving = [];
        drop();
        drawn = { narrow, view };
        const frame = around([frameOf(narrow), ...view.parts.map(reachOf)]);
        frames.set(narrow, frame);
        svg.setAttribute('viewBox', `${frame[0]} ${frame[1]} ${sizeOf(frame).join(' ')}`);
        svg.classList.toggle('sc-quiet', quiet);
        svg.classList.toggle('sc-narrow', narrow);

        nodes.forEach((record, key) => {
            if (keys.has(key)) {
                return;
            }

            nodes.delete(key);

            if (quiet || record.part.enter === 'now') {
                record.g.remove();
            } else {
                record.g.classList.add('sc-out');
                record.g.removeAttribute('tabindex');
                window.setTimeout(() => record.g.remove(), GONE_MS);
            }
        });

        let after = null;
        view.parts.forEach((part) => {
            let record = nodes.get(part.key);
            const before = record?.part;

            if (!record) {
                const g = element('g', 'sc-part');
                g.dataset.key = part.key;
                record = { g, body: g.appendChild(element('g', 'sc-body')) };
                nodes.set(part.key, record);
                const spot = after === null ? svg.firstElementChild : after.nextElementSibling;
                svg.insertBefore(g, spot);
                g.classList.toggle(`sc-in-${part.enter ?? 'fade'}`, !quiet);
            }

            record.part = part;
            dress(record);

            if (place(record) || !before) {
                moving.push([record, before]);
            }

            after = record.g;
        });

        const apart = Math.min(APART_MS, WAVE_MS / Math.max(1, moving.length));
        nodes.forEach(({ g }) => {
            g.style.transitionDelay = '';
            g.style.removeProperty('--sc-d');
        });

        if (!quiet) {
            moving.forEach(([record, before], index) => {
                const delay = record.part.joined ? 0 : Math.round(index * apart);
                record.g.style.transitionDelay = `${delay}ms`;
                record.g.style.setProperty('--sc-d', `${delay}ms`);
                travel(record, delay, before);

                if (record.part.swell) {
                    land(record, delay);
                } else if (PIECES.includes(record.part.shape) && (before || record.part.from)) {
                    land(record, delay + MOVE_MS - 60);
                }
            });
        }

        if (choose) {
            paintRow(view.choices, view.buttons);
        }
    };

    const visible = () => canvas.clientWidth > 0;

    const settle = () => {
        window.clearTimeout(timer);

        if (shown !== null) {
            shown.queue = [];
        }
    };

    const paint = (state, { instant = false } = {}) => {
        const before = shown?.state;
        settle();
        const queue = instant || calm() || before === undefined || !tool.between ? [] : tool.between(scene, before, state);
        shown = { state: queue[0] ?? state, queue: [...queue.slice(1), ...(queue.length > 0 ? [state] : [])], last: state };

        if (!visible()) {
            shown = { state, queue: [], last: state };
            drawn = null;

            return 0;
        }

        draw(instant);

        const on = () => {
            if (shown.queue.length > 0) {
                timer = window.setTimeout(() => {
                    shown.state = shown.queue.shift();
                    draw(false);
                    on();
                }, MOVE_MS + 60);
            }
        };

        on();

        return queue.length * (MOVE_MS + 60);
    };

    const recordOf = (target) => {
        const g = target.closest?.('.sc-part');

        return g ? [...nodes.values()].find((record) => record.g === g) ?? null : null;
    };
    const pointOf = ({ clientX, clientY }) => new DOMPoint(clientX, clientY).matrixTransform(svg.getScreenCTM().inverse());

    function drop() {
        hold?.hands?.forEach(({ copy }) => copy.remove());
        hold?.hands?.forEach(({ record }) => record.g.classList.remove('sc-away'));
        hold = null;
    }

    const refuse = (source) => {
        const marked = source?.g ?? source;
        marked?.classList.remove('sc-no');
        marked?.getBoundingClientRect();
        marked?.classList.add('sc-no');
        window.setTimeout(() => marked?.classList.remove('sc-no'), WRONG_MS);
    };

    const press = (action, source) => {
        if (shown.queue.length > 0) {
            const { last } = shown;
            settle();
            shown.state = last;
            draw(true);
        }

        if (act(action, (source?.g ?? source)?.getBoundingClientRect()) === 'wrong') {
            refuse(source);
        }
    };

    const startDrag = () => {
        const { record } = hold;
        const keys = record.part.along ?? [record.part.key];
        hold.by = 0;
        hold.last = hold.from;
        hold.hands = keys.map((key) => nodes.get(key)).filter(Boolean).map((held) => {
            const copy = held.g.cloneNode(true);
            copy.classList.add('sc-hand');
            ['role', 'tabindex', 'aria-label'].forEach((name) => copy.removeAttribute(name));
            held.g.classList.add('sc-away');
            svg.append(copy);

            return { record: held, copy };
        });
    };

    const turnHands = (point) => {
        const { part } = hold.record;
        const more = angleOf(part, point) - angleOf(part, hold.last);
        hold.by += more - Math.round(more / 360) * 360;
        hold.last = point;
        hold.hands.forEach(({ record, copy }) => {
            copy.style.transform = transformOf({ ...record.part, turn: record.part.turn + hold.by * record.part.gear });
        });
    };

    const moveHands = (point) => {
        const { slide } = hold.record.part;

        if (slide === 'turn') {
            turnHands(point);

            return;
        }

        const [x, y] = [point.x - hold.from.x, slide === 'x' ? 0 : point.y - hold.from.y];
        hold.by = x;
        hold.hands.forEach(({ record, copy }) => {
            const scale = RESIZED.includes(record.part.shape) ? record.part.w / record.size : 1;
            copy.style.transform = transformOf({ x: record.part.x + x, y: record.part.y + y }, scale);
        });
    };

    const letGo = (event) => {
        const point = pointOf(event);
        const { part } = hold.record;
        const [zone] = drawn.view.parts
            .filter((each) => each.zone !== undefined && inside(boxOf(each), point))
            .sort((a, b) => area(boxOf(a)) - area(boxOf(b)));
        const { record, hands, by } = hold;
        hands.forEach((hand) => {
            hand.record.g.style.transitionDelay = '0ms';
            hand.record.g.classList.add('sc-held');
            hand.record.g.style.transform = hand.copy.style.transform;
        });
        svg.getBoundingClientRect();
        hands.forEach((hand) => hand.record.g.classList.remove('sc-held'));
        drop();
        hands.forEach((hand) => {
            hand.record.g.style.transform = hand.record.transform;
        });

        if (part.slide) {
            press({ ...part.grab, by }, record);
        } else if (zone) {
            press({ ...part.grab, ...zone.zone }, record);
        }
    };

    if (act !== null) {
        svg.addEventListener('mousedown', (event) => event.preventDefault());
        svg.addEventListener('pointerdown', (event) => {
            dropped = false;
            const record = recordOf(event.target);

            if (event.button === 0 && hold === null && record?.part.grab !== undefined && shown.queue.length === 0) {
                hold = { id: event.pointerId, record, from: pointOf(event), x: event.clientX, y: event.clientY, hands: null };
            }
        });
        svg.addEventListener('pointermove', (event) => {
            if (hold?.id !== event.pointerId) {
                return;
            }

            if (event.buttons === 0) {
                drop();

                return;
            }

            if (hold.hands === null) {
                if (Math.hypot(event.clientX - hold.x, event.clientY - hold.y) < DRAG_PX) {
                    return;
                }

                svg.setPointerCapture(event.pointerId);
                startDrag();
            }

            moveHands(pointOf(event));
        });
        svg.addEventListener('pointerup', (event) => {
            if (hold?.id !== event.pointerId) {
                return;
            }

            if (hold.hands === null) {
                hold = null;

                return;
            }

            dropped = true;
            letGo(event);
        });
        svg.addEventListener('pointercancel', (event) => {
            if (hold?.id === event.pointerId) {
                drop();
            }
        });
        svg.addEventListener('touchmove', (event) => {
            if (hold !== null && event.cancelable) {
                event.preventDefault();
            }
        }, { passive: false });
        svg.addEventListener('click', (event) => {
            const record = recordOf(event.target);

            if (!dropped && record?.part.press !== undefined) {
                press(record.part.press, record);
            }

            dropped = false;
        });
        svg.addEventListener('keydown', (event) => {
            const record = ['Enter', ' '].includes(event.key) ? recordOf(event.target) : null;

            if (record?.part.press === undefined || event.ctrlKey || event.altKey || event.metaKey) {
                return;
            }

            event.preventDefault();

            if (event.repeat) {
                return;
            }

            const { key } = record.part;
            press(record.part.press, record);
            const again = nodes.get(key)?.g;
            (again?.hasAttribute('tabindex') ? again : svg.querySelector('[tabindex]') ?? row.querySelector('button'))?.focus({ preventScroll: true });
        });
        row.addEventListener('click', (event) => {
            const button = event.target.closest('button');

            if (button) {
                const { choices, buttons } = drawn.view;
                press([...choices, ...buttons][[...row.children].indexOf(button)].action, button);
            }
        });
    }

    new ResizeObserver(() => {
        if (shown !== null && visible() && (drawn === null || drawn.narrow !== isNarrow())) {
            const { last } = shown;
            settle();
            shown.state = last;
            draw(true);
        }
    }).observe(canvas);

    const reserve = () => {
        if (!visible() || shown === null) {
            return;
        }

        if (drawn === null || drawn.narrow !== isNarrow()) {
            draw(true);
        }

        if (choose) {
            row.style.minHeight = '';
            const heights = everyState().map((state) => {
                const { choices, buttons } = tool.view(scene, state, drawn.narrow, words);
                paintRow(choices, buttons);

                return row.offsetHeight;
            });
            paintRow(drawn.view.choices, drawn.view.buttons);
            row.style.minHeight = `${Math.max(...heights)}px`;
        }
    };

    return {
        paint,
        refuse,
        reserve,
        scale: () => (visible() && shown !== null ? scaleOf(isNarrow()) : 0),
        reset: () => {
            canvas.style.height = '';
            canvas.style.removeProperty('--sc-most');
        },
        stretch: (free) => {
            if (visible() && drawn !== null) {
                const [width, height] = sizeOf(frameOf(drawn.narrow));
                canvas.style.height = `${Math.min((canvas.clientWidth * height) / width, canvas.clientHeight + Math.max(0, free))}px`;
            }
        },
        shrink: (over, leastScale, leastPart) => {
            if (visible() && (drawn?.narrow || leastScale === null)) {
                const { height } = svg.getBoundingClientRect();
                const wanted = Math.floor(height - over);

                if (wanted >= (leastScale === null ? height * leastPart : sizeOf(frameOf(true))[1] * leastScale)) {
                    canvas.style.setProperty('--sc-most', `${wanted}px`);

                    return true;
                }
            }

            return false;
        },
        loosen: () => {
            row.style.minHeight = '';
        },
    };
}

export function picture(host, tool, scene, state, words) {
    const view = tool.view(scene, state, false, words);
    const svg = element('svg', 'sc-view sc-quiet');
    svg.setAttribute('viewBox', `0 0 ${view.width} ${view.height}`);
    svg.setAttribute('aria-hidden', 'true');
    view.parts.forEach((part) => {
        const g = svg.appendChild(element('g', 'sc-part'));
        g.dataset.key = part.key;
        g.style.transform = transformOf(part);
        g.innerHTML = markupOf(part.word ? { ...part, text: phrase(words, ...[part.word].flat()) } : part);
    });
    host.append(svg);
}

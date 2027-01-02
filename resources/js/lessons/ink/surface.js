import { layoutOf, scrollerOf } from '../layout.js';
import { add, clear, isUsed, newSheet, redo, rub, settle, strokeOf, takeBack, undo } from './strokes.js';

const WIDE = 1600;
const LEAST_WIDE = 736;
const AREA = 4_000_000;
const PALM_PX = 80;
const PAIR_MS = 200;
const NEAR = 1.5;
const TRAIL_MS = 1000;
const MARK = 0.35;
const RED = '#ff2b2b';
const PEN_BACK = 5;

const halfway = (a, b) => [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2];

function trace(pad, points) {
    pad.moveTo(...points[0]);

    if (points.length === 1) {
        pad.lineTo(points[0][0] + 0.01, points[0][1]);

        return;
    }

    for (let index = 1; index < points.length - 1; index += 1) {
        pad.quadraticCurveTo(...points[index], ...halfway(points[index], points[index + 1]));
    }

    pad.lineTo(...points.at(-1));
}

function paint(pad, { colour, width }, lines) {
    pad.strokeStyle = colour;
    pad.lineWidth = width;
    pad.beginPath();
    lines.forEach((points) => trace(pad, points));
    pad.stroke();
}

export function startSurface(surface, { brush, changed, card }) {
    const [done, live] = [...surface.querySelectorAll('canvas')].map((canvas) => canvas.getContext('2d'));
    const hands = new Map();
    let store = [];
    let sheet = newSheet();
    let size = { width: 0, height: 0 };
    let hover = null;
    let edges = null;
    let trail = [];
    let penSeen = false;
    let frame = 0;
    let stale = false;
    let pair = null;
    const fingers = new Map();

    const grain = () => Math.max(1, LEAST_WIDE / size.width);
    const wipe = (pad) => pad.clearRect(0, 0, WIDE, (WIDE * size.height) / size.width + 1);

    const cardMoves = () => card() !== null && getComputedStyle(card()).overflowY === 'auto';
    const headOf = () => card().querySelector('.ls-strip')?.offsetHeight ?? 0;
    const shift = () => (cardMoves() ? (card().scrollTop / size.width) * WIDE : 0);

    const place = (pad, held, draw) => {
        const moved = held ? shift() : 0;

        if (moved === 0) {
            draw();

            return;
        }

        pad.save();
        pad.beginPath();
        pad.rect(0, (headOf() / size.width) * WIDE, WIDE, (WIDE * size.height) / size.width);
        pad.clip();
        pad.translate(0, -moved);
        draw();
        pad.restore();
    };

    const drawDone = () => {
        const marks = new Map();
        const pens = [];

        sheet.strokes.forEach((stroke) => {
            if (stroke.kind === 'pen') {
                pens.push(stroke);
            } else {
                marks.set(stroke.line, [...(marks.get(stroke.line) ?? []), stroke]);
            }
        });
        stale = false;
        wipe(done);
        done.globalAlpha = MARK;
        marks.forEach((pieces) => place(done, pieces[0].held, () => paint(done, pieces[0], pieces.map(({ points }) => points))));
        done.globalAlpha = 1;
        pens.forEach((stroke) => place(done, stroke.held, () => paint(done, stroke, [stroke.points])));
    };

    const drawRing = ([x, y], radius) => {
        live.beginPath();
        live.arc(x, y, radius, 0, 2 * Math.PI);
        live.fillStyle = '#ffffffb3';
        live.fill();
        live.lineWidth = 3 * grain();
        live.strokeStyle = '#14183a';
        live.stroke();
    };

    const drawTrail = () => {
        const now = performance.now();
        trail = trail.filter(({ until }) => until > now);
        trail.forEach(({ from, till, until }) => {
            paint(live, { colour: RED, width: (12 * grain() * (until - now)) / TRAIL_MS }, [[from, till]]);
        });
    };

    const drawHead = ([x, y]) => {
        [['#ff2b2b59', 20], [RED, 11], ['#fff', 4]].forEach(([colour, radius]) => {
            live.beginPath();
            live.arc(x, y, radius * grain(), 0, 2 * Math.PI);
            live.fillStyle = colour;
            live.fill();
        });
    };

    const drawLive = () => {
        const heads = [...hands.values()].filter(({ style }) => style.kind === 'laser' || style.kind === 'rub')
            .map(({ style, points }) => [style, points.at(-1)]);

        if (hover !== null) {
            heads.push([brush(false), hover]);
        }

        wipe(live);
        hands.forEach(({ style, points }) => {
            if (style.colour) {
                paint(live, style, [points]);
            }
        });
        drawTrail();
        heads.forEach(([style, point]) => {
            if (style.kind === 'rub') {
                drawRing(point, style.width * grain());
            } else if (style.kind === 'laser') {
                drawHead(point);
            }
        });
    };

    const soon = () => {
        frame ||= requestAnimationFrame(() => {
            frame = 0;

            if (stale) {
                drawDone();
            }

            drawLive();

            if (trail.length > 0) {
                soon();
            }
        });
    };

    const drawNext = ({ style, points }) => {
        const [before, last, point] = [points.at(-3), points.at(-2), points.at(-1)];
        const start = before ? halfway(before, last) : last;

        live.strokeStyle = style.colour;
        live.lineWidth = style.width;
        live.beginPath();
        live.moveTo(...start);
        live.quadraticCurveTo(...last, ...halfway(last, point));
        live.lineTo(...point);
        live.stroke();
    };

    const end = (id) => {
        const hand = hands.get(id);

        if (!hand) {
            return;
        }

        const { style, points } = hand;
        hands.delete(id);
        hover = style.colour || hand.isTouch ? null : points.at(-1);

        if (surface.hasPointerCapture(id)) {
            surface.releasePointerCapture(id);
        }

        if (style.colour) {
            const held = hand.onCard && cardMoves();
            const moved = held ? shift() : 0;
            const stroke = strokeOf({ ...style, held }, points.map(([x, y]) => [x, y + moved]));
            add(sheet, stroke);

            if (style.kind === 'pen' && moved === 0) {
                paint(done, stroke, [stroke.points]);
            } else {
                drawDone();
            }
        } else if (style.kind === 'rub') {
            settle(sheet);
            drawDone();
        }

        drawLive();
        changed();
    };

    const finish = () => [...hands.keys()].forEach(end);

    const drop = (id) => {
        hands.delete(id);
        drawLive();
    };

    const pick = () => {
        const layout = layoutOf();
        const kept = store.find((one) => one.layout === layout);
        sheet = kept ?? newSheet(layout);

        if (!kept) {
            store.splice(0, store.length, ...store.filter(isUsed), sheet);
        }

        drawDone();
        drawLive();
        changed();
    };

    const fit = (always) => {
        const { width, height } = surface.getBoundingClientRect();
        const isNew = width !== size.width || height !== size.height;

        if (width === 0 || height === 0 || !(isNew || always)) {
            return;
        }

        finish();

        if (isNew) {
            const scale = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(AREA / (width * height)));
            size = { width, height };
            hover = null;
            [done, live].forEach((pad) => {
                pad.canvas.width = Math.round(width * scale);
                pad.canvas.height = Math.round(height * scale);
                pad.setTransform((width * scale) / WIDE, 0, 0, (width * scale) / WIDE, 0, 0);
                pad.lineCap = 'round';
                pad.lineJoin = 'round';
            });
        }

        pick();
    };

    const pointOf = ({ clientX, clientY }, { left, top, width }) => [((clientX - left) / width) * WIDE, ((clientY - top) / width) * WIDE];
    const isOnCard = ({ clientX, clientY }) => {
        if (!cardMoves()) {
            return false;
        }

        const { left, right, top } = card().getBoundingClientRect();

        return clientX >= left && clientX <= right && clientY >= top + headOf();
    };
    const isPalm = ({ width, height }) => width > PALM_PX || height > PALM_PX;

    const point = (hand, next) => {
        const last = hand.points.at(-1);

        if (Math.hypot(next[0] - last[0], next[1] - last[1]) < NEAR) {
            return;
        }

        if (hand.style.kind === 'rub') {
            stale = rub(sheet, last, next, hand.style.width * grain(), shift()) || stale;
        } else if (hand.style.kind === 'laser') {
            trail.push({ from: last, till: next, until: performance.now() + TRAIL_MS });
        }

        if (!hand.style.colour) {
            hand.points = [next];
            soon();

            return;
        }

        hand.points.push(next);
        drawNext(hand);
    };

    const drawBack = (id) => {
        if (hands.get(id)?.style.kind === 'rub') {
            takeBack(sheet);
            drawDone();
        } else if (hands.get(id)?.style.kind === 'laser') {
            trail = [];
        }

        drop(id);
        changed();
    };

    const startPair = (event) => {
        fingers.set(event.pointerId, { since: event.timeStamp, y: event.clientY });
        const [first, second, third] = [...fingers];
        const scroller = second && !third && event.timeStamp - first[1].since <= PAIR_MS ? scrollerOf(card()) : null;

        if (scroller === null) {
            return false;
        }

        pair = { scroller, ids: [first[0], second[0]] };
        drawBack(first[0]);
        pair.ids.forEach((id) => surface.setPointerCapture(id));

        return true;
    };

    const movePair = (event) => {
        const finger = fingers.get(event.pointerId);

        if (pair.ids.includes(event.pointerId)) {
            pair.scroller.scrollTop -= (event.clientY - finger.y) / pair.ids.length;
            finger.y = event.clientY;
        }
    };

    const liftFinger = (id) => {
        fingers.delete(id);

        if (pair?.ids.every((one) => !fingers.has(one))) {
            pair = null;
        }
    };

    const press = (event) => {
        const isTouch = event.pointerType === 'touch';

        if (![0, PEN_BACK].includes(event.button) || isPalm(event)) {
            return;
        }

        if (isTouch && (pair !== null || startPair(event) || penSeen)) {
            event.preventDefault();

            return;
        }

        if (event.pointerType === 'pen' && !penSeen) {
            penSeen = true;
            [...hands].filter(([, hand]) => hand.isTouch).forEach(([id]) => drop(id));
        }

        event.preventDefault();
        end(event.pointerId);
        edges = surface.getBoundingClientRect();
        hover = null;
        surface.setPointerCapture(event.pointerId);
        const { kind, colour, width } = brush(event.button === PEN_BACK);
        const hand = { style: { kind, colour, width: colour ? width * grain() : width }, edges, isTouch, onCard: isOnCard(event), points: [pointOf(event, edges)] };
        hands.set(event.pointerId, hand);

        if (kind === 'rub') {
            stale = rub(sheet, hand.points[0], hand.points[0], width * grain(), shift());
        }

        if (colour) {
            paint(live, hand.style, [hand.points]);
        } else {
            soon();
        }
    };

    const move = (event) => {
        if (pair !== null && fingers.has(event.pointerId)) {
            movePair(event);

            return;
        }

        const hand = hands.get(event.pointerId);

        if (!hand) {
            if (event.pointerType !== 'touch' && event.buttons === 0) {
                edges ??= surface.getBoundingClientRect();
                const next = pointOf(event, edges);
                const { kind } = brush(false);

                if (kind === 'laser' && hover !== null) {
                    trail.push({ from: hover, till: next, until: performance.now() + TRAIL_MS });
                }

                hover = next;

                if (kind === 'laser' || kind === 'rub') {
                    soon();
                }
            }

            return;
        }

        if (isPalm(event) && hand.style.kind !== 'laser') {
            if (!hand.style.colour) {
                takeBack(sheet);
                drawDone();
            }

            drop(event.pointerId);

            return;
        }

        const seen = event.getCoalescedEvents?.() ?? [];
        (seen.length > 0 ? seen : [event]).forEach((one) => point(hand, pointOf(one, hand.edges)));
    };

    surface.addEventListener('pointerdown', press);
    surface.addEventListener('pointermove', move);
    surface.addEventListener('pointerenter', () => {
        edges = null;
    });
    surface.addEventListener('pointerleave', () => {
        hover = null;
        soon();
    });
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((name) => surface.addEventListener(name, (event) => {
        liftFinger(event.pointerId);
        end(event.pointerId);
    }));
    surface.addEventListener('contextmenu', (event) => event.preventDefault());
    surface.addEventListener('touchstart', (event) => event.preventDefault(), { passive: false });
    document.addEventListener('scroll', (event) => {
        edges = null;

        if (size.width > 0 && event.target === card()) {
            stale = true;
            soon();
        }
    }, { capture: true, passive: true });
    new ResizeObserver(() => fit(false)).observe(surface);

    const act = (change) => () => {
        finish();
        const was = change(sheet);
        drawDone();
        changed();

        return was;
    };

    return {
        finish,
        undo: act(undo),
        redo: act(redo),
        clear: act(clear),
        can: () => ({ undo: sheet.past.length > 0 || sheet.before !== null, redo: sheet.future.length > 0, clear: sheet.strokes.length > 0 }),
        show: (kept) => {
            finish();
            trail = [];
            store = kept;
            fit(true);
        },
        allowFingers: () => {
            penSeen = false;
        },
        use: (kind) => {
            finish();
            live.canvas.style.opacity = kind === 'mark' ? MARK : 1;
            drawLive();
        },
    };
}

import { DRAG } from './constants.js';

const within = (rect, x, y) => x >= rect.left && x <= rect.right && y >= rect.top && y <= rect.bottom;

const toward = (grab, rects, dx, dy) => {
    const far = Math.hypot(dx, dy);
    let best = -1;
    let top = DRAG.cone;

    rects.forEach((rect, index) => {
        const tx = (rect.left + rect.right) / 2 - grab.cx;
        const ty = (rect.top + rect.bottom) / 2 - grab.cy;
        const away = Math.hypot(tx, ty);
        const cos = (tx * dx + ty * dy) / (away * far);

        if (cos > top && far >= Math.max(DRAG.pullMin, away * DRAG.pull)) {
            top = cos;
            best = index;
        }
    });

    return best;
};

export function aimAt(grab, rects, x, y) {
    const under = rects.findIndex((rect) => within(rect, x, y));

    if (under >= 0 || rects.length > DRAG.aimGroups || (x === grab.x && y === grab.y)) return under;

    return toward(grab, rects, x - grab.x, y - grab.y);
}

export function landing(grab, rects, trail, now) {
    const last = trail.at(-1);
    const aimed = aimAt(grab, rects, last.x, last.y);

    if (aimed >= 0) return aimed;
    if (rects.length > DRAG.aimGroups || Math.hypot(last.x - grab.x, last.y - grab.y) < DRAG.throwTravel) return -1;

    const from = trail.find(({ at }) => now - at <= DRAG.throwWindow) ?? last;
    const passed = Math.max(8, now - from.at);
    const vx = (last.x - from.x) / passed;
    const vy = (last.y - from.y) / passed;

    return Math.hypot(vx, vy) < DRAG.throwSpeed
        ? -1
        : aimAt(grab, rects, last.x + vx * DRAG.throwAhead, last.y + vy * DRAG.throwAhead);
}

export function remember(trail, point) {
    trail.push(point);
    while (trail.length > 2 && point.at - trail[1].at > DRAG.throwWindow) trail.shift();
}

export function pose(grab, x, y) {
    const dx = x - grab.x;
    const dy = y - grab.y;
    const far = Math.min(1, Math.max(0, (Math.hypot(dx, dy) - DRAG.slack) / grab.reach));
    const lean = Math.max(-DRAG.lean, Math.min(DRAG.lean, dx / DRAG.leanPer));

    return `translate3d(${dx + grab.ox}px, ${dy + grab.oy}px, 0) rotate(${lean}deg) scale(${DRAG.lift - far * grab.shrink})`;
}

export function shrinkFor(card, tray) {
    return Math.max(0.12, Math.min(0.58, DRAG.lift - (Math.min(tray.width, tray.height * 1.6) * 0.62) / card.width));
}

const grabCard = (node, { clientX, clientY }) => {
    const style = getComputedStyle(node);
    const matrix = style.transform === 'none' ? new DOMMatrix() : new DOMMatrix(style.transform);
    const [ox, oy] = style.transformOrigin.split(' ').map(parseFloat);
    const home = node.parentNode.getBoundingClientRect();
    const left = home.left + node.offsetLeft;
    const top = home.top + node.offsetTop;
    const local = matrix.inverse().transformPoint(new DOMPoint(clientX - left - ox, clientY - top - oy));
    const px = local.x + ox;
    const py = local.y + oy;

    node.style.transformOrigin = `${px}px ${py}px`;

    return {
        x: clientX,
        y: clientY,
        ox: clientX - left - px,
        oy: clientY - top - py,
        cx: left + node.offsetWidth / 2,
        cy: top + node.offsetHeight / 2,
        reach: Math.max(70, node.offsetHeight * 0.55),
        width: node.offsetWidth,
    };
};

export function createDrag({ allows, rects, onHold, onAim, onDrop }) {
    let held = null;

    const paint = () => {
        if (! held) return;

        held.frame = 0;

        const { x, y } = held.trail.at(-1);
        const aimed = aimAt(held.grab, held.rects, x, y);

        held.node.style.transform = pose(held.grab, x, y);

        if (aimed !== held.aimed) {
            held.aimed = aimed;
            onAim(aimed);
        }
    };

    const end = (target, at) => {
        const { node, id, pointer, frame } = held;

        held = null;
        window.cancelAnimationFrame(frame);
        node.classList.remove('is-held');
        if (node.hasPointerCapture?.(pointer)) node.releasePointerCapture(pointer);
        onAim(-1);
        onDrop({ node, id, target, at });
    };

    return {
        get id() {
            return held?.id ?? null;
        },

        cancel() {
            if (held) end(-1, 0);
        },

        bind(node, id) {
            node.addEventListener('pointerdown', (event) => {
                if (held || event.button > 0 || event.target.closest('button') || ! allows(id)) return;

                event.preventDefault();

                const places = rects();

                held = { node, id, pointer: event.pointerId, rects: places, trail: [], frame: 0, aimed: -1, grab: grabCard(node, event) };
                held.grab.shrink = shrinkFor(held.grab, places[0]);
                remember(held.trail, { x: event.clientX, y: event.clientY, at: event.timeStamp });
                node.setPointerCapture(event.pointerId);
                node.classList.add('is-held');
                node.style.transform = pose(held.grab, event.clientX, event.clientY);
                onHold(id);
            });
            node.addEventListener('pointermove', (event) => {
                if (held?.node !== node || event.pointerId !== held.pointer) return;

                remember(held.trail, { x: event.clientX, y: event.clientY, at: event.timeStamp });
                held.frame ||= window.requestAnimationFrame(paint);
            });
            node.addEventListener('pointerup', (event) => {
                if (held?.node !== node || event.pointerId !== held.pointer) return;

                remember(held.trail, { x: event.clientX, y: event.clientY, at: event.timeStamp });
                end(landing(held.grab, held.rects, held.trail, event.timeStamp), event.timeStamp);
            });
            ['pointercancel', 'lostpointercapture'].forEach((type) => node.addEventListener(type, (event) => {
                if (held?.node === node && event.pointerId === held.pointer) end(-1, 0);
            }));
        },
    };
}

const SVG_NS = 'http://www.w3.org/2000/svg';
const ROD_PITCH = 60;
const BEAD_RX = 27;
const BEAD_GAP = 1.6;
const FRAME = 14;
const FIELD_GAP = 4;
const SIDE = FRAME + FIELD_GAP;
const BAR = 9;
const BAR_GAP = 2;
const DIGIT_ROW = 34;
const LOWER_BEAD_NAMES = [1, 2, 3, 4];
const BEAD_NAMES = ['upper', ...LOWER_BEAD_NAMES];
const BEAD_TONES = ['upper', 'lower-1', 'lower-2', 'lower-3', 'lower-4'];

const STATIC_PITCH = 40;
const PITCH_RANGE = Object.freeze([34, 46]);
const SLACK_RANGE = Object.freeze([1, 1.45]);
const UPPER_TRAVEL = 0.9;
const MIN_ROD_PX = 40;

const TAP_SLOP_PX = 8;
const FLICK_PX_PER_MS = 0.35;
const FLICK_WINDOW_MS = 80;
const BEAD_PACE_MS = 28;
const ROD_PACE_MS = 45;
const REST_GAP = 0.012;
const FRAME_MS = 1000 / 60;

export const MAX_RODS = 13;

const clampTo = (value, [low, high]) => Math.min(high, Math.max(low, value));

export function digitsOf(value, rods) {
    const count = Math.max(1, Math.trunc(Number(rods)) || 1);
    const whole = Math.abs(Math.trunc(Number(value))) || 0;
    const text = String(whole).padStart(count, '0').slice(-count);

    return text.split('').map(Number);
}

export function valueOf(digits) {
    return digits.reduce((total, digit) => total * 10 + digit, 0);
}

export function groupDigits(value) {
    return String(value).replace(/\B(?=(\d{3})+$)/g, ' ');
}

export function pressBead(digit, bead) {
    const lower = digit % 5;
    if (bead === 'upper') return digit >= 5 ? digit - 5 : digit + 5;
    const position = Number(bead);
    if (!LOWER_BEAD_NAMES.includes(position)) return digit;

    return digit - lower + (lower >= position ? position - 1 : position);
}

export function beadsFor(digit) {
    const lower = digit % 5;

    return [digit >= 5 ? 1 : 0, ...LOWER_BEAD_NAMES.map((bead) => (bead <= lower ? 0 : 1))];
}

export function readDigit([upper, ...lower]) {
    return (upper >= 0.5 ? 5 : 0) + lower.filter((position) => position < 0.5).length;
}

export function pushBeads(positions, bead, to) {
    const at = clampTo(to, [0, 1]);

    return positions.map((position, index) => {
        if (index === bead) return at;
        if (bead === 0 || index === 0) return position;

        return index < bead ? Math.min(position, at) : Math.max(position, at);
    });
}

export function settleSide(position, speed = 0) {
    if (Math.abs(speed) >= FLICK_PX_PER_MS) return speed > 0 ? 1 : 0;

    return position >= 0.5 ? 1 : 0;
}

export function settleBeads(positions, bead, speed = 0) {
    return pushBeads(positions.map((position) => settleSide(position)), bead, settleSide(positions[bead], speed));
}

export function approach(from, to, elapsed, pace = BEAD_PACE_MS) {
    const next = to + (from - to) * Math.exp(-elapsed / pace);

    return Math.abs(next - to) < REST_GAP ? to : next;
}

export function mostRods(width) {
    const rods = Math.floor(((width / MIN_ROD_PX) * ROD_PITCH - SIDE * 2) / ROD_PITCH + 1e-6);

    return clampTo(rods, [1, MAX_RODS]);
}

function geometry({ rods, pitch, upperTravel, lowerTravel, right = null, scale = 1 }) {
    const width = rods * ROD_PITCH + SIDE * 2;
    const bar = SIDE + pitch + upperTravel + BAR_GAP;
    const low = bar + BAR + BAR_GAP;
    const height = low + pitch * 4 + lowerTravel + SIDE;

    return { rods, pitch, upperTravel, lowerTravel, scale, width, height, bar, low, right: right ?? width, left: (right ?? width) - width };
}

export function fitAbacus({ width, height, rods, digits = true }) {
    const fixed = SIDE * 2 + BAR + BAR_GAP * 2 + (digits ? DIGIT_ROW : 0);
    const tall = (pitch, slack) => fixed + pitch * (5 + (1 + UPPER_TRAVEL) * slack);
    const room = width > 0 && height > 0;
    const scale = room
        ? Math.min(width / (rods * ROD_PITCH + SIDE * 2), height / tall(PITCH_RANGE[0], SLACK_RANGE[0]))
        : 1;
    const free = (room ? height / scale : tall(STATIC_PITCH, 1)) - fixed;
    const pitch = clampTo(free / (6 + UPPER_TRAVEL), PITCH_RANGE);
    const slack = clampTo((free / pitch - 5) / (1 + UPPER_TRAVEL), SLACK_RANGE);

    return geometry({
        rods,
        pitch,
        upperTravel: pitch * slack * UPPER_TRAVEL,
        lowerTravel: pitch * slack,
        right: 0,
        scale,
    });
}

function svgNode(tag, attributes = {}) {
    const node = document.createElementNS(SVG_NS, tag);
    setAll(node, attributes);

    return node;
}

function setAll(node, attributes) {
    Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, String(value)));
}

const num = (value) => Math.round(value * 100) / 100;

function rodX(g, place) {
    return g.right - SIDE - ROD_PITCH * (place + 0.5);
}

function beadY(g, bead, position) {
    if (bead === 0) return SIDE + g.pitch / 2 + position * g.upperTravel;

    return g.low + (bead - 0.5) * g.pitch + position * g.lowerTravel;
}

let drawings = 0;

function buildInk() {
    drawings += 1;
    const id = (name) => `ma-abacus-${drawings}-${name}`;
    const defs = svgNode('defs');
    const gradient = (name, tag, attributes, stops, className = '') => {
        const node = svgNode(tag, { id: id(name), ...attributes });
        if (className) node.setAttribute('class', className);
        stops.forEach(([offset, stop]) => node.append(svgNode('stop', { offset, class: `ma-abacus__stop--${stop}` })));
        defs.append(node);
    };
    const down = { x1: 0, y1: 0, x2: 0, y2: 1 };
    const across = { x1: 0, y1: 0, x2: 1, y2: 0 };

    BEAD_TONES.forEach((tone) => {
        gradient(`${tone}-lit`, 'linearGradient', { x1: 0.3, y1: 0, x2: 0.55, y2: 1 }, [[0, 'light'], [0.52, 'bead']], `ma-abacus__tone--${tone}`);
        gradient(`${tone}-shade`, 'linearGradient', down, [[0, 'shade-top'], [1, 'shade-end']], `ma-abacus__tone--${tone}`);
    });
    gradient('wood', 'linearGradient', { x1: 0, y1: 0, x2: 0.12, y2: 1 }, [[0, 'wood-light'], [0.3, 'wood'], [1, 'wood-deep']]);
    gradient('gloss', 'linearGradient', down, [[0, 'gloss'], [0.6, 'gloss-end']]);
    gradient('bar', 'linearGradient', down, [[0, 'bar-light'], [0.45, 'bar'], [1, 'bar-deep']]);
    gradient('rod', 'linearGradient', across, [[0, 'rod'], [0.35, 'rod-light'], [1, 'rod-deep']]);
    gradient('fall', 'linearGradient', down, [[0, 'fall'], [1, 'fall-end']]);
    gradient('fall-side', 'linearGradient', across, [[0, 'fall'], [1, 'fall-end']]);
    gradient('drop', 'radialGradient', {}, [[0.45, 'drop'], [1, 'drop-end']]);

    return { defs, fill: (name) => `url(#${id(name)})` };
}

function beadShape(height) {
    const half = height / 2;
    const waist = num(half * 0.34);
    const ridge = num(half * 0.3);
    const y = num(half);

    return {
        body: `M${-BEAD_RX} 0C${-BEAD_RX} ${-waist} -18.5 ${-y} -11 ${-y}H11C18.5 ${-y} ${BEAD_RX} ${-waist} ${BEAD_RX} 0C${BEAD_RX} ${waist} 18.5 ${y} 11 ${y}H-11C-18.5 ${y} ${-BEAD_RX} ${waist} ${-BEAD_RX} 0Z`,
        shade: `M${-BEAD_RX} 0Q0 ${num(ridge * 2)} ${BEAD_RX} 0C${BEAD_RX} ${waist} 18.5 ${y} 11 ${y}H-11C-18.5 ${y} ${-BEAD_RX} ${waist} ${-BEAD_RX} 0Z`,
        shine: `M-17.5 ${num(-half * 0.3)}C-15.5 ${num(-half * 0.62)} -12 ${num(-half * 0.8)} -8.5 ${num(-half * 0.8)}H1C3.5 ${num(-half * 0.8)} 3.5 ${num(-half * 0.6)} 1 ${num(-half * 0.58)}C-6 ${num(-half * 0.54)} -11 ${num(-half * 0.44)} -14.5 ${num(-half * 0.2)}C-16 ${num(-half * 0.08)} -18.3 ${num(-half * 0.14)} -17.5 ${num(-half * 0.3)}Z`,
    };
}

function buildBead(ink, bead) {
    const tone = BEAD_TONES[bead];
    const group = svgNode('g', { class: `ma-abacus__bead ma-abacus__tone--${tone}`, 'data-bead': BEAD_NAMES[bead] });
    const drop = svgNode('ellipse', { class: 'ma-abacus__drop', cx: 3, rx: BEAD_RX, fill: ink.fill('drop') });
    const hit = svgNode('rect', { class: 'ma-abacus__hit', x: -ROD_PITCH / 2, width: ROD_PITCH });
    const body = svgNode('path', { class: 'ma-abacus__body', fill: ink.fill(`${tone}-lit`) });
    const shade = svgNode('path', { class: 'ma-abacus__shade', fill: ink.fill(`${tone}-shade`) });
    const shine = svgNode('path', { class: 'ma-abacus__shine' });
    group.append(drop, hit, body, shade, shine);

    return {
        group,
        shape(g, shapes) {
            setAll(drop, { cy: num(g.pitch * 0.17), ry: num(g.pitch * 0.5) });
            setAll(hit, { y: num(-g.pitch / 2), height: num(g.pitch) });
            body.setAttribute('d', shapes.body);
            shade.setAttribute('d', shapes.shade);
            shine.setAttribute('d', shapes.shine);
        },
    };
}

function buildRodParts(ink) {
    const line = svgNode('rect', { class: 'ma-abacus__rod-line', width: 5, y: FRAME, fill: ink.fill('rod') });
    const beads = BEAD_NAMES.map((name, bead) => buildBead(ink, bead));

    return {
        line,
        beads,
        nodes: [line, ...beads.map((bead) => bead.group)],
        shape(g, place, shapes) {
            setAll(line, { x: num(rodX(g, place) - 2.5), height: num(g.height - FRAME * 2) });
            beads.forEach((bead) => bead.shape(g, shapes));
        },
    };
}

function ringPath(g) {
    const { left, width, height } = g;
    const box = (inset, radius) => {
        const x = num(left + inset);
        const y = inset;
        const w = num(width - inset * 2 - radius * 2);
        const h = num(height - inset * 2 - radius * 2);

        return `M${x + radius} ${y}h${w}a${radius} ${radius} 0 0 1 ${radius} ${radius}v${h}a${radius} ${radius} 0 0 1 ${-radius} ${radius}h${-w}a${radius} ${radius} 0 0 1 ${-radius} ${-radius}v${-h}a${radius} ${radius} 0 0 1 ${radius} ${-radius}z`;
    };

    return `${box(0.75, 15)}${box(FRAME, 7)}`;
}

function buildFrame(ink) {
    const field = svgNode('rect', { class: 'ma-abacus__field', x: 0, y: FRAME - 2, rx: 7 });
    const fall = svgNode('rect', { y: FRAME, height: 12, fill: ink.fill('fall') });
    const fallSide = svgNode('rect', { y: FRAME, width: 9, fill: ink.fill('fall-side') });
    const bar = svgNode('rect', { class: 'ma-abacus__bar', height: BAR, fill: ink.fill('bar') });
    const barFall = svgNode('rect', { height: 6, fill: ink.fill('fall') });
    const wood = svgNode('path', { class: 'ma-abacus__wood', 'fill-rule': 'evenodd', fill: ink.fill('wood') });
    const gloss = svgNode('rect', { class: 'ma-abacus__gloss', y: 3, rx: 12.5, stroke: ink.fill('gloss') });

    return {
        under: [field, fall, fallSide, barFall],
        bar,
        over: [wood, gloss],
        shape(g) {
            const inner = num(g.width - FRAME * 2);
            const x = num(g.left + FRAME);
            setAll(field, { x: num(g.left + FRAME - 2), width: num(inner + 4), height: num(g.height - FRAME * 2 + 4) });
            setAll(fall, { x, width: inner });
            setAll(fallSide, { x, height: num(g.height - FRAME * 2) });
            setAll(barFall, { x, width: inner, y: num(g.bar + BAR) });
            setAll(bar, { x, width: inner, y: num(g.bar) });
            wood.setAttribute('d', ringPath(g));
            setAll(gloss, { x: num(g.left + 3), width: num(g.width - 6), height: num(g.height - 6) });
        },
    };
}

const hasDot = (place) => place % 3 === 0;

function buildDot() {
    return svgNode('circle', { class: 'ma-abacus__dot', r: 3 });
}

function placeDot(dot, g, place) {
    setAll(dot, { cx: num(rodX(g, place)), cy: num(g.bar + BAR / 2) });
}

function buildDigitText() {
    return svgNode('text', { class: 'ma-abacus__digit', 'text-anchor': 'middle', 'aria-hidden': 'true' });
}

function placeDigitText(text, g, place) {
    setAll(text, { x: num(rodX(g, place)), y: num(g.height + 27) });
}

export function createAbacus({ value = 0, rods, label = '', decorative = false, showDigits = true } = {}) {
    const digits = digitsOf(value, Math.max(1, rods || String(Math.abs(Math.trunc(Number(value)) || 0)).length));
    const g = geometry({ rods: digits.length, pitch: STATIC_PITCH, upperTravel: STATIC_PITCH, lowerTravel: STATIC_PITCH });
    const ink = buildInk();
    const frame = buildFrame(ink);
    const shapes = beadShape(g.pitch - BEAD_GAP);
    const svg = svgNode('svg', {
        class: 'ma-abacus ma-abacus--static',
        viewBox: `0 0 ${g.width} ${g.height + (showDigits ? DIGIT_ROW : 0)}`,
        focusable: 'false',
    });
    if (decorative) {
        svg.setAttribute('aria-hidden', 'true');
    } else {
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', label);
    }

    frame.shape(g);
    svg.append(ink.defs, ...frame.under);
    digits.forEach((digit, index) => {
        const place = digits.length - 1 - index;
        const parts = buildRodParts(ink);
        parts.shape(g, place, shapes);
        beadsFor(digit).forEach((position, bead) => {
            parts.beads[bead].group.setAttribute('transform', `translate(${num(rodX(g, place))} ${num(beadY(g, bead, position))})`);
        });
        svg.append(...parts.nodes);
    });
    svg.append(frame.bar);
    digits.forEach((digit, index) => {
        const place = digits.length - 1 - index;
        if (!hasDot(place)) return;
        const dot = buildDot();
        placeDot(dot, g, place);
        svg.append(dot);
    });
    svg.append(...frame.over);
    if (showDigits) {
        digits.forEach((digit, index) => {
            const text = buildDigitText();
            placeDigitText(text, g, digits.length - 1 - index);
            text.textContent = String(digit);
            svg.append(text);
        });
    }

    return svg;
}

const lessMotion = () => Boolean(globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches);

export function createInteractiveAbacus({ rods, onChange = null, onRest = null, labels = {} } = {}) {
    const ink = buildInk();
    const frame = buildFrame(ink);
    const svg = svgNode('svg', { class: 'ma-abacus ma-abacus--interactive', role: 'group', 'aria-label': labels.group || '' });
    const rodLayer = svgNode('g');
    const dotLayer = svgNode('g');
    const digitLayer = svgNode('g', { class: 'ma-abacus__digits' });
    const holds = new Map();
    let places = [];
    let leaving = [];
    let room = { width: 0, height: 0, digits: true };
    let shown = clampTo(Math.trunc(Number(rods)) || 1, [1, MAX_RODS]);
    let g = null;
    let shapes = null;
    let running = false;
    let lastTick = null;
    let unrested = false;

    svg.append(ink.defs, ...frame.under, rodLayer, frame.bar, dotLayer, ...frame.over, digitLayer);

    const value = () => valueOf(places.map((rod) => rod.digit).reverse());

    function drawRod(rod) {
        rod.positions.forEach((position, bead) => {
            if (rod.drawn[bead] === position) return;
            rod.drawn[bead] = position;
            rod.parts.beads[bead].group.style.transform = `translate(${num(rodX(g, rod.place))}px, ${num(beadY(g, bead, position))}px)`;
        });
    }

    function shapeRod(rod) {
        rod.parts.shape(g, rod.place, shapes);
        setAll(rod.focus, { x: num(rodX(g, rod.place) - ROD_PITCH / 2 + 2), y: FRAME + 2, height: num(g.height - FRAME * 2 - 4) });
        placeDigitText(rod.text, g, rod.place);
        if (rod.dot) placeDot(rod.dot, g, rod.place);
        rod.drawn = [];
        drawRod(rod);
    }

    function layOut() {
        const before = g;
        g = fitAbacus({ ...room, rods: shown });
        svg.setAttribute('viewBox', `${num(g.left)} 0 ${num(g.width)} ${num(g.height + (room.digits ? DIGIT_ROW : 0))}`);
        svg.style.width = `${num(g.width * g.scale)}px`;
        svg.style.height = `${num((g.height + (room.digits ? DIGIT_ROW : 0)) * g.scale)}px`;
        digitLayer.setAttribute('visibility', room.digits ? 'visible' : 'hidden');
        frame.shape(g);
        if (before && before.pitch === g.pitch && before.lowerTravel === g.lowerTravel) return;
        shapes = beadShape(g.pitch - BEAD_GAP);
        [...places, ...leaving].forEach(shapeRod);
    }

    function nameRod(rod) {
        const place = 10 ** rod.place;
        rod.node.setAttribute('aria-valuenow', String(rod.digit));
        rod.node.setAttribute('aria-valuetext', groupDigits(rod.digit * place));
        rod.text.textContent = String(rod.digit);
    }

    function addRod(place) {
        const amount = 10 ** place;
        const parts = buildRodParts(ink);
        const node = svgNode('g', {
            class: 'ma-abacus__rod',
            role: 'slider',
            tabindex: 0,
            'aria-orientation': 'vertical',
            'aria-valuemin': 0,
            'aria-valuemax': 9,
            'aria-label': typeof labels.rod === 'function' ? labels.rod(groupDigits(amount)) : groupDigits(amount),
            'data-rod': place,
        });
        const focus = svgNode('rect', { class: 'ma-abacus__focus', width: ROD_PITCH - 4, rx: 8 });
        const text = buildDigitText();
        const dot = hasDot(place) ? buildDot() : null;
        node.append(focus, ...parts.nodes);
        rodLayer.prepend(node);
        digitLayer.prepend(text);
        if (dot) dotLayer.append(dot);
        const rod = { place, digit: 0, positions: beadsFor(0), targets: beadsFor(0), drawn: [], node, parts, focus, text, dot };
        nameRod(rod);
        shapeRod(rod);
        places.push(rod);
    }

    function dropRod(rod) {
        [rod.node, rod.text, rod.dot].forEach((node) => node?.remove());
    }

    function changed() {
        unrested = true;
        onChange?.(value());
    }

    function readRod(rod) {
        const digit = readDigit(rod.targets);
        if (digit === rod.digit) return false;
        rod.digit = digit;
        nameRod(rod);

        return true;
    }

    function wake() {
        if (running) return;
        running = true;
        lastTick = null;
        requestAnimationFrame(tick);
    }

    function stepRod(rod, elapsed, jump) {
        const held = holds.get(rod);
        const next = rod.positions.map((position, bead) => {
            if (held?.bead === bead) return position;

            return jump ? rod.targets[bead] : approach(position, rod.targets[bead], elapsed);
        });
        const before = rod.positions;
        rod.positions = held ? pushBeads(next, held.bead, next[held.bead]) : next;
        drawRod(rod);

        return held && elapsed > 0
            ? rod.positions.some((position, bead) => position !== before[bead])
            : rod.positions.some((position, bead) => position !== rod.targets[bead]);
    }

    function stepShown(elapsed, jump) {
        if (shown === places.length) return false;
        const gap = approach(shown - places.length, 0, elapsed, ROD_PACE_MS);
        shown = jump ? places.length : places.length + gap;
        leaving = leaving.filter((rod) => {
            if (rod.place < shown) return true;
            dropRod(rod);

            return false;
        });
        layOut();

        return shown !== places.length;
    }

    function tick(now) {
        const elapsed = lastTick === null ? FRAME_MS : Math.max(0, now - lastTick);
        const jump = lessMotion();
        lastTick = now;
        const growing = stepShown(elapsed, jump);
        const moving = places.map((rod) => stepRod(rod, elapsed, jump)).some(Boolean);
        if (moving || growing) {
            requestAnimationFrame(tick);

            return;
        }
        running = false;
        if (unrested && holds.size === 0) {
            unrested = false;
            onRest?.(value());
        }
    }

    function turnTo(rod, digit) {
        rod.targets = beadsFor(digit);
        wake();

        return readRod(rod);
    }

    function setValue(next, { animate = true } = {}) {
        const digits = digitsOf(next, places.length).reverse();
        const turned = places.map((rod) => turnTo(rod, digits[rod.place])).some(Boolean);
        if (!animate) {
            places.forEach((rod) => {
                rod.positions = [...rod.targets];
                drawRod(rod);
            });
        }

        return turned;
    }

    function setRods(count, { animate = true } = {}) {
        const wanted = clampTo(Math.trunc(count), [1, MAX_RODS]);
        const before = value();
        while (places.length > wanted) {
            const rod = places.pop();
            release(rod);
            rod.node.setAttribute('tabindex', -1);
            rod.node.setAttribute('aria-hidden', 'true');
            leaving.push(rod);
        }
        while (places.length < wanted) {
            const place = places.length;
            leaving = leaving.filter((rod) => {
                if (rod.place !== place) return true;
                dropRod(rod);

                return false;
            });
            addRod(place);
        }
        if (animate) wake();
        else stepShown(0, true);
        if (value() !== before) changed();
    }

    function release(rod) {
        const held = holds.get(rod);
        if (!held) return null;
        holds.delete(rod);
        held.group.classList?.remove('is-held');

        return held;
    }

    const heldBy = (pointerId) => [...holds].find(([, held]) => held.pointerId === pointerId)?.[0] ?? null;

    function speedOf({ samples }, now) {
        const last = samples.at(-1);
        const recent = samples.filter((sample) => last.at - sample.at <= FLICK_WINDOW_MS);
        const first = recent[0];
        if (recent.length < 2 || now - last.at > FLICK_WINDOW_MS || last.at === first.at) return 0;

        return (last.y - first.y) / (last.at - first.at);
    }

    svg.addEventListener('pointerdown', (event) => {
        if (event.button !== 0) return;
        const bead = event.target.closest?.('[data-bead]');
        const node = bead?.closest('[data-rod]');
        const rod = places.find((each) => each.node === node);
        if (!rod || holds.has(rod)) return;
        const index = BEAD_NAMES.findIndex((name) => String(name) === bead.getAttribute('data-bead'));
        svg.setPointerCapture?.(event.pointerId);
        holds.set(rod, {
            pointerId: event.pointerId,
            bead: index,
            group: rod.parts.beads[index].group,
            from: rod.positions[index],
            y: event.clientY,
            moved: false,
            samples: [{ y: event.clientY, at: event.timeStamp }],
        });
        rod.parts.beads[index].group.classList?.add('is-held');
        node.focus?.({ preventScroll: true });
    });

    svg.addEventListener('pointermove', (event) => {
        const rod = heldBy(event.pointerId);
        if (!rod) return;
        const held = holds.get(rod);
        const way = event.clientY - held.y;
        held.samples.push({ y: event.clientY, at: event.timeStamp });
        held.samples = held.samples.slice(-12);
        held.moved ||= Math.abs(way) >= TAP_SLOP_PX;
        const at = held.from + way / ((held.bead === 0 ? g.upperTravel : g.lowerTravel) * g.scale);
        rod.positions = pushBeads(rod.positions, held.bead, at);
        wake();
        if (!held.moved) return;
        rod.targets = pushBeads(rod.targets, held.bead, at);
        if (readRod(rod)) changed();
    });

    function letGo(event, finished) {
        const rod = heldBy(event.pointerId);
        if (!rod) return;
        const held = release(rod);
        if (held.moved) rod.targets = settleBeads(rod.targets, held.bead, finished ? speedOf(held, event.timeStamp) : 0);
        else if (finished) rod.targets = beadsFor(pressBead(rod.digit, BEAD_NAMES[held.bead]));
        wake();
        if (readRod(rod)) changed();
    }

    svg.addEventListener('pointerup', (event) => letGo(event, true));
    svg.addEventListener('pointercancel', (event) => letGo(event, false));
    svg.addEventListener('lostpointercapture', (event) => letGo(event, false));
    svg.addEventListener('mousedown', (event) => event.preventDefault());
    svg.addEventListener('contextmenu', (event) => event.preventDefault());

    svg.addEventListener('keydown', (event) => {
        const node = event.target.closest?.('[data-rod]');
        const rod = places.find((each) => each.node === node);
        if (!rod || event.ctrlKey || event.metaKey || event.altKey) return;
        let next = null;
        if (event.key === 'ArrowUp') next = Math.min(9, rod.digit + 1);
        else if (event.key === 'ArrowDown') next = Math.max(0, rod.digit - 1);
        else if (event.key === 'Home') next = 0;
        else if (event.key === 'End') next = 9;
        else if (/^[0-9]$/.test(event.key)) next = Number(event.key);
        if (next === null) return;
        event.preventDefault();
        if (holds.has(rod)) return;
        if (turnTo(rod, next)) changed();
    });

    layOut();
    while (places.length < shown) addRod(places.length);

    return {
        element: svg,
        get rods() {
            return places.length;
        },
        getValue: value,
        setValue,
        setRods,
        fit(next) {
            room = { ...room, ...next };
            layOut();
        },
        clear() {
            [...holds.keys()].forEach(release);
            if (setValue(0)) changed();
        },
    };
}

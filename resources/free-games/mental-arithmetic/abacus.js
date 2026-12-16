const SVG_NS = 'http://www.w3.org/2000/svg';
const ROD_PITCH = 60;
const BEAD_RX = 26;
const LOWER_BEAD_NAMES = [1, 2, 3, 4];

const STATIC_LAYOUT = Object.freeze({ pitch: 40, margin: 14 });
const INTERACTIVE_LAYOUT = Object.freeze({ pitch: 50, margin: 10 });

export function digitsOf(value, rods) {
    const count = Math.max(1, Math.trunc(Number(rods)) || 1);
    const whole = Math.abs(Math.trunc(Number(value))) || 0;
    const text = String(whole).padStart(count, '0').slice(-count);

    return text.split('').map(Number);
}

export function valueOf(digits) {
    return digits.reduce((total, digit) => total * 10 + digit, 0);
}

export function fitValue(value, rods) {
    return Number.isInteger(value) && value >= 0 && value < 10 ** rods ? value : 0;
}

export function pressBead(digit, bead) {
    const lower = digit % 5;
    if (bead === 'upper') return digit >= 5 ? digit - 5 : digit + 5;
    const position = Number(bead);
    if (!LOWER_BEAD_NAMES.includes(position)) return digit;

    return digit - lower + (lower >= position ? position - 1 : position);
}

function svgNode(tag, attributes = {}) {
    const node = document.createElementNS(SVG_NS, tag);
    Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, String(value)));

    return node;
}

function geometry(rods, { pitch, margin }) {
    const top = margin + 4;
    const bar = top + pitch * 2 + 2;
    const low = bar + 10;
    const lowEnd = low + pitch * 5;

    return {
        pitch,
        margin,
        rods,
        x0: margin + 4,
        top,
        bar,
        low,
        width: rods * ROD_PITCH + margin * 2 + 8,
        height: lowEnd + margin + 8,
        beadRy: pitch * 0.4625,
    };
}

function rodX(g, index) {
    return g.x0 + ROD_PITCH * index + ROD_PITCH / 2;
}

function beadY(g, bead, digit) {
    const lower = digit % 5;
    if (bead === 'upper') return g.top + (digit >= 5 ? 1.5 : 0.5) * g.pitch;

    return g.low + (bead <= lower ? bead - 0.5 : bead + 0.5) * g.pitch;
}

function buildBead(g, bead) {
    const tone = bead === 'upper' ? 'upper' : `lower-${bead}`;
    const group = svgNode('g', { class: `ma-abacus__bead ma-abacus__bead--${tone}`, 'data-bead': bead });
    group.append(
        svgNode('rect', {
            class: 'ma-abacus__hit',
            x: -ROD_PITCH / 2,
            y: -g.pitch / 2,
            width: ROD_PITCH,
            height: g.pitch,
        }),
        svgNode('ellipse', { class: 'ma-abacus__body', cx: 0, cy: 0, rx: BEAD_RX, ry: g.beadRy }),
        svgNode('ellipse', { class: 'ma-abacus__shine', cx: -7, cy: -g.beadRy * 0.43, rx: 11, ry: 4 }),
    );

    return group;
}

function placeBead(group, x, y, animated) {
    if (animated) group.style.transform = `translate(${x}px, ${y}px)`;
    else group.setAttribute('transform', `translate(${x} ${y})`);
}

function buildFrame(g) {
    const frame = svgNode('g', { class: 'ma-abacus__chrome' });
    const innerWidth = g.width - g.margin * 2;
    frame.append(
        svgNode('rect', { class: 'ma-abacus__wood', width: g.width, height: g.height, rx: 16 }),
        svgNode('rect', { class: 'ma-abacus__wood-edge', x: 1.5, y: 1.5, width: g.width - 3, height: g.height - 3, rx: 15 }),
        svgNode('rect', {
            class: 'ma-abacus__field',
            x: g.margin,
            y: g.margin,
            width: innerWidth,
            height: g.height - g.margin * 2,
            rx: 8,
        }),
    );

    return frame;
}

function buildRodLine(g, index) {
    const x = rodX(g, index);

    return svgNode('path', { class: 'ma-abacus__rod-line', d: `M${x} ${g.top}V${g.height - g.margin}` });
}

function buildBar(g) {
    const group = svgNode('g', { class: 'ma-abacus__crossbar' });
    group.append(svgNode('rect', {
        class: 'ma-abacus__bar',
        x: g.margin,
        y: g.bar,
        width: g.width - g.margin * 2,
        height: 8,
    }));
    for (let index = 0; index < g.rods; index += 1) {
        if ((g.rods - 1 - index) % 3 === 0) {
            group.append(svgNode('circle', { class: 'ma-abacus__dot', cx: rodX(g, index), cy: g.bar + 4, r: 3 }));
        }
    }

    return group;
}

function buildDigitText(g, index, digit) {
    const text = svgNode('text', {
        class: 'ma-abacus__digit',
        x: rodX(g, index),
        y: g.height + 26,
        'text-anchor': 'middle',
        'aria-hidden': 'true',
    });
    text.textContent = String(digit);

    return text;
}

export function createAbacus({ value = 0, rods, label = '', decorative = false, showDigits = true } = {}) {
    const digits = digitsOf(value, Math.max(1, rods || String(Math.abs(Math.trunc(Number(value)) || 0)).length));
    const g = geometry(digits.length, STATIC_LAYOUT);
    const svg = svgNode('svg', {
        class: 'ma-abacus ma-abacus--static',
        viewBox: `0 0 ${g.width} ${g.height + (showDigits ? 34 : 0)}`,
        focusable: 'false',
    });
    if (decorative) {
        svg.setAttribute('aria-hidden', 'true');
    } else {
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', label);
    }

    svg.append(buildFrame(g));
    digits.forEach((digit, index) => {
        svg.append(buildRodLine(g, index));
        ['upper', ...LOWER_BEAD_NAMES].forEach((bead) => {
            const node = buildBead(g, bead);
            placeBead(node, rodX(g, index), beadY(g, bead, digit), false);
            svg.append(node);
        });
    });
    svg.append(buildBar(g));
    if (showDigits) digits.forEach((digit, index) => svg.append(buildDigitText(g, index, digit)));

    return svg;
}

export function createInteractiveAbacus({ rods, onChange = null, labels = {} } = {}) {
    const count = Math.max(1, Math.trunc(Number(rods)) || 1);
    const g = geometry(count, INTERACTIVE_LAYOUT);
    const digits = new Array(count).fill(0);
    const rodNodes = [];
    const svg = svgNode('svg', {
        class: 'ma-abacus ma-abacus--interactive',
        viewBox: `0 0 ${g.width} ${g.height + 34}`,
        role: 'group',
        'aria-label': labels.group || '',
    });
    svg.setAttribute('style', `--ma-abacus-ratio: ${(g.width / (g.height + 34)).toFixed(4)}`);

    svg.append(buildFrame(g));
    for (let index = 0; index < count; index += 1) {
        const x = rodX(g, index);
        const place = 10 ** (count - 1 - index);
        const rod = svgNode('g', {
            class: 'ma-abacus__rod',
            role: 'slider',
            tabindex: 0,
            'aria-orientation': 'vertical',
            'aria-valuemin': 0,
            'aria-valuemax': 9,
            'aria-valuenow': 0,
            'aria-label': typeof labels.rod === 'function' ? labels.rod(place) : String(place),
            'data-rod': index,
        });
        rod.append(
            svgNode('rect', {
                class: 'ma-abacus__focus',
                x: x - ROD_PITCH / 2 + 2,
                y: g.margin + 2,
                width: ROD_PITCH - 4,
                height: g.height - g.margin * 2 - 4,
                rx: 8,
            }),
            buildRodLine(g, index),
        );
        const beads = {};
        ['upper', ...LOWER_BEAD_NAMES].forEach((bead) => {
            beads[bead] = buildBead(g, bead);
            rod.append(beads[bead]);
        });
        const text = buildDigitText(g, index, 0);
        svg.append(rod, text);
        rodNodes.push({ rod, beads, text });
    }
    svg.append(buildBar(g));

    function render() {
        rodNodes.forEach(({ rod, beads, text }, index) => {
            Object.entries(beads).forEach(([bead, node]) => {
                const name = bead === 'upper' ? 'upper' : Number(bead);
                placeBead(node, rodX(g, index), beadY(g, name, digits[index]), true);
            });
            rod.setAttribute('aria-valuenow', String(digits[index]));
            text.textContent = String(digits[index]);
        });
    }

    function commit(index, digit) {
        if (digit === digits[index]) return;
        digits[index] = digit;
        render();
        onChange?.(valueOf(digits));
    }

    svg.addEventListener('click', (event) => {
        const bead = event.target.closest?.('[data-bead]');
        const rod = bead?.closest('[data-rod]');
        if (!bead || !rod) return;
        const index = Number(rod.getAttribute('data-rod'));
        const name = bead.getAttribute('data-bead');
        commit(index, pressBead(digits[index], name === 'upper' ? 'upper' : Number(name)));
    });

    svg.addEventListener('keydown', (event) => {
        const rod = event.target.closest?.('[data-rod]');
        if (!rod || event.ctrlKey || event.metaKey || event.altKey) return;
        const index = Number(rod.getAttribute('data-rod'));
        let next = null;
        if (event.key === 'ArrowUp') next = Math.min(9, digits[index] + 1);
        else if (event.key === 'ArrowDown') next = Math.max(0, digits[index] - 1);
        else if (event.key === 'Home') next = 0;
        else if (event.key === 'End') next = 9;
        else if (/^[0-9]$/.test(event.key)) next = Number(event.key);
        if (next === null) return;
        event.preventDefault();
        commit(index, next);
    });

    function setValue(value) {
        digitsOf(value, count).forEach((digit, index) => {
            digits[index] = digit;
        });
        render();
    }

    render();

    return {
        element: svg,
        rods: count,
        getValue: () => valueOf(digits),
        setValue,
        clear() {
            const changed = valueOf(digits) !== 0;
            setValue(0);
            if (changed) onChange?.(0);
        },
    };
}

import { drawing } from './drawing.js';
import { pile, trays } from './table.js';

const PADDING = 12;

const place = (node, values) => Object.entries(values).forEach(([name, value]) => node.style.setProperty(`--${name}`, Number(value.toFixed(2))));

const make = (name, className) => {
    const node = document.createElement(name);
    node.className = className;

    return node;
};

function thingNode(source) {
    const node = make(source ? 'img' : 'span', `ls-thing${source ? '' : ' ls-dot'}`);

    if (source) {
        node.alt = '';
        node.src = source;
    }

    return node;
}

function layTable(host, scene, source, words) {
    const grouped = scene.type === 'groups' ? trays(scene, words) : { things: pile(scene.total, scene.item), boxes: [] };
    const loose = pile(scene.total, scene.item);
    const nodes = [];

    grouped.boxes.forEach((box) => {
        const kind = box.rest ? ' ls-rest' : '';
        const tray = make('div', `ls-tray${kind}`);
        const label = make('b', `ls-tag${kind}`);
        place(tray, { l: box.x, t: box.y, b: box.width, g: box.height });
        place(label, { l: box.x + box.width / 2, t: box.y });
        label.textContent = box.label;

        [[box.before, 'prepend'], [box.more, 'append']].filter(([words]) => words).forEach(([words, put]) => {
            const beside = document.createElement('span');
            beside.textContent = words;
            label[put](beside);
        });

        nodes.push(tray, label);
    });

    grouped.things.forEach(([left, top, size], order) => {
        const node = thingNode(source);
        const [looseLeft, looseTop, looseSize] = loose[order];
        place(node, { l: left, t: top, s: size, 'loose-l': looseLeft, 'loose-t': looseTop, 'loose-s': looseSize, n: order });
        nodes.push(node);
    });

    host.replaceChildren(...nodes);
}

function fit(svg) {
    const bench = make('div', 'ls-bench');
    const copy = svg.cloneNode(true);
    bench.append(copy);
    document.body.append(bench);
    const box = copy.getBBox();
    bench.remove();

    if (box.width > 0) {
        svg.setAttribute('viewBox', [box.x - PADDING, box.y - PADDING, box.width + PADDING * 2, box.height + PADDING * 2].join(' '));
    }
}

function drawFigure(host, scene, source, words) {
    const holder = document.createElement('template');
    holder.innerHTML = drawing(scene, source, words);
    const svg = holder.content.firstElementChild;
    host.replaceChildren(svg);
    fit(svg);

    return svg;
}

export function drawScenes(root) {
    const figures = [];
    const words = JSON.parse(root.querySelector('[data-scene-words]')?.dataset.sceneWords ?? 'null');

    root.querySelectorAll('[data-scene]').forEach((host) => {
        const said = host.textContent.trim();
        const kept = [...host.childNodes];

        try {
            const scene = JSON.parse(host.dataset.scene);

            if (host.matches('.ls-table')) {
                layTable(host, scene, host.dataset.thing, words);
            } else {
                figures.push(drawFigure(host, scene, host.dataset.thing, words));
            }

            host.setAttribute('role', 'img');
            host.setAttribute('aria-label', said);
            host.classList.add('ls-drawn');
        } catch (error) {
            host.replaceChildren(...kept);
            window.reportError?.(error);
        }
    });

    if (figures.length > 0 && document.fonts) {
        Promise.all([600, 700].map((weight) => document.fonts.load(`${weight} 60px Onest`)))
            .then(() => figures.forEach(fit))
            .catch(() => {});
    }
}

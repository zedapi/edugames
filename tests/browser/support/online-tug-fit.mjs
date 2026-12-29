export const audit = (page, options = {}) => page.evaluate(({ scale = 1, short = false, narrow = false, least = 16 }) => {
    const root = document.querySelector('[data-match]');
    const faults = [];
    const find = (selector) => root.querySelector(selector);
    const all = (selector) => [...root.querySelectorAll(selector)];
    const shown = (node) => Boolean(node) && node.checkVisibility({ visibilityProperty: true }) && node.getBoundingClientRect().width > 1;
    const EMPTY_TOP = 0.08;
    const round = (value) => Math.round(value * 10) / 10;
    const say = (rect) => `${round(rect.left)},${round(rect.top)}..${round(rect.right)},${round(rect.bottom)}`;
    const cross = (a, b) => ({ left: Math.max(a.left, b.left), top: Math.max(a.top, b.top), right: Math.min(a.right, b.right), bottom: Math.min(a.bottom, b.bottom) });
    const clips = (node) => ['auto', 'scroll', 'hidden', 'clip'].includes(getComputedStyle(node).overflowY) || ['auto', 'scroll', 'hidden', 'clip'].includes(getComputedStyle(node).overflowX);
    const page = { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };
    const pen = document.createElement('canvas').getContext('2d');

    const clipped = (node, rect) => {
        let seen = cross(rect, page);

        for (let parent = node; parent && parent !== document.body; parent = parent.parentElement) {
            if (clips(parent)) {
                seen = cross(seen, parent.getBoundingClientRect());
            }
        }

        return seen;
    };

    const scrollerOf = (node) => {
        for (let parent = node; parent && parent !== root; parent = parent.parentElement) {
            if (['auto', 'scroll'].includes(getComputedStyle(parent).overflowY) && parent.scrollHeight > parent.clientHeight + 1) {
                return parent;
            }
        }

        return null;
    };

    const lines = (node) => {
        const range = document.createRange();
        const text = node.textContent.trim();
        const style = getComputedStyle(node);

        range.selectNodeContents(node);
        pen.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        const ink = pen.measureText(text);
        const over = Math.max(0, ink.fontBoundingBoxAscent - ink.actualBoundingBoxAscent);
        const under = Math.max(0, ink.fontBoundingBoxDescent - ink.actualBoundingBoxDescent);

        return [...range.getClientRects()].filter((rect) => rect.width > 0.5).map((rect) => ({ left: rect.left, right: rect.right, top: rect.top + over, bottom: rect.bottom - under }));
    };

    const TEXTS = {
        clock: '[data-clock-value], .og-clock__endless svg',
        set: '[data-set-name]',
        watchers: '[data-watchers-count]',
        follow: '.og-follow__label, .og-follow__choice span',
        score: '[data-score]',
        tag: '[data-tag]',
        name: '[data-name]',
        role: '[data-role]',
        question: '[data-question-text]',
        letter: '.og-answer__letter',
        answer: '[data-answer-text]',
        verdict: '[data-verdict]',
        spent: '[data-spent]',
        sending: '[data-sending]',
        missing: '[data-picture-missing] span',
        notice: '[data-notice-title], [data-notice-text], [data-notice-time], [data-notice-action]',
    };
    const BOXES = {
        picture: '[data-picture-image]',
        button: '[data-answer]',
        tool: '.og-tool',
        eye: '[data-watchers]',
        choice: '.og-follow__choice',
        turn: '[data-turn], [data-turn-text]',
        plate: '.og-plate',
        count: '[data-count]',
        steps: '[data-step]',
        sign: '.og-notice__icon',
        action: '[data-notice-action]',
    };
    const items = [];

    for (const [kind, selector] of Object.entries(TEXTS)) {
        for (const node of all(selector).filter(shown)) {
            if (!node.textContent.trim() && node.tagName !== 'svg') {
                continue;
            }

            const parts = node.tagName === 'svg' ? [node.getBoundingClientRect()] : lines(node);

            parts.forEach((rect, line) => items.push({ kind, node, rect, name: `${kind}${line ? `#${line + 1}` : ''}`, text: true }));
        }
    }

    for (const [kind, selector] of Object.entries(BOXES)) {
        all(selector).filter(shown).forEach((node, index) => items.push({ kind, node, rect: node.getBoundingClientRect(), name: `${kind}${index + 1}` }));
    }

    const seen = items.map((item) => ({ ...item, rect: clipped(item.node, item.rect) })).filter(({ rect }) => rect.right - rect.left > 1 && rect.bottom - rect.top > 1);

    seen.forEach((a, index) => {
        for (const b of seen.slice(index + 1)) {
            if (a.node === b.node || a.node.contains(b.node) || b.node.contains(a.node)) {
                continue;
            }

            const both = cross(a.rect, b.rect);

            if (both.right - both.left > 1 && both.bottom - both.top > 1) {
                faults.push(`${a.name} lies on ${b.name} (${say(both)})`);
            }
        }
    });

    for (const { node, rect, name, kind } of items) {
        const scroller = scrollerOf(node);
        const frame = scroller ? scroller.getBoundingClientRect() : page;
        const cutByDots = ['name', 'set'].includes(kind);

        if (!cutByDots && (rect.left < frame.left - 1 || rect.right > frame.right + 1)) {
            faults.push(`${name} is wider than its place (${say(rect)} in ${say(frame)})`);
        }

        if (!scroller && (rect.top < -0.5 || rect.bottom > page.bottom + 0.5)) {
            faults.push(`${name} is outside the window (${say(rect)})`);
        }

        if (scroller) {
            const top = rect.top - frame.top + scroller.scrollTop;
            const bottom = rect.bottom - frame.top + scroller.scrollTop;

            if (top < -1 || bottom > scroller.scrollHeight + 1) {
                faults.push(`${name} cannot be reached by scrolling (${round(top)}..${round(bottom)} of ${scroller.scrollHeight})`);
            }
        }

        const home = node.closest('[data-answer], .og-plate, [data-notice-action], [data-turn], .og-follow__choice, .og-panel__body, .og-notice, .og-bar');

        if (!scroller && !cutByDots && home && home !== node) {
            const box = home.getBoundingClientRect();

            if (rect.left < box.left - 1 || rect.right > box.right + 1 || rect.top < box.top - 1 || rect.bottom > box.bottom + 1) {
                faults.push(`${name} leaves its box ${home.className} (${say(rect)} in ${say(box)})`);
            }
        }

        const button = node.closest('[data-answer]');

        if (button && button !== node) {
            const box = button.getBoundingClientRect();

            if (rect.left < box.left || rect.right > box.right || rect.top < box.top || rect.bottom > box.bottom) {
                faults.push(`${name} leaves its button (${say(rect)} in ${say(box)})`);
            }
        }
    }

    for (const node of [document.querySelector('#online-game'), document.querySelector('[data-view="match"]'), root, ...root.querySelectorAll('*')]) {
        if (!shown(node) || node.closest('.og-arena, .sr-only, .og-wait, svg')) {
            continue;
        }

        const style = getComputedStyle(node);
        const wide = node.scrollWidth > node.clientWidth + 1;
        const high = node.scrollHeight > node.clientHeight + 1;
        const name = node.dataset.view || node.id || node.className;

        if (['hidden', 'clip'].includes(style.overflowX) && style.textOverflow !== 'ellipsis' && wide) {
            faults.push(`${name} cuts ${node.scrollWidth - node.clientWidth} px at the side`);
        }

        if (['hidden', 'clip'].includes(style.overflowY) && style.textOverflow !== 'ellipsis' && high) {
            faults.push(`${name} cuts ${node.scrollHeight - node.clientHeight} px below`);
        }
    }

    const scroll = document.scrollingElement;

    if (scroll.scrollWidth > window.innerWidth || scroll.scrollHeight > window.innerHeight) {
        faults.push(`the page scrolls ${scroll.scrollWidth}x${scroll.scrollHeight}`);
    }

    const answers = all('[data-answer]').filter(shown);
    const open = !shown(find('[data-notice-box]'));
    const still = () => [find('.og-bar'), find('[data-stage]'), ...all('.og-plate')].map((node) => say(node.getBoundingClientRect())).join();
    const before = still();
    const scrollers = [find('[data-body]'), find('[data-side-box]'), find('[data-question-text]'), find('[data-answers]'), find('[data-notice-box]')];
    const kept = scrollers.map((node) => node.scrollTop);

    const reach = (node, rects, name, owner = node) => {
        const scroller = scrollerOf(node);

        rects().forEach((ignored, index) => {
            let rect = rects()[index];

            if (scroller) {
                const frame = scroller.getBoundingClientRect();

                if (rect.bottom > frame.bottom - 1) {
                    scroller.scrollTop += rect.bottom - frame.bottom + 3;
                } else if (rect.top < frame.top + 1) {
                    scroller.scrollTop -= frame.top - rect.top + 3;
                }

                rect = rects()[index];
            }

            const free = clipped(node, rect);

            if (rect.bottom - rect.top - (free.bottom - free.top) > 1.5 || rect.right - rect.left - (free.right - free.left) > 1.5) {
                faults.push(`${name} is cut even after scrolling (${say(rect)} seen ${say(free)})`);
            }

            const inset = Math.min(6, (rect.bottom - rect.top) / 3, (rect.right - rect.left) / 3);
            const points = [[(rect.left + rect.right) / 2, (rect.top + rect.bottom) / 2], [rect.left + inset, rect.top + inset], [rect.right - inset, rect.top + inset], [rect.left + inset, rect.bottom - inset], [rect.right - inset, rect.bottom - inset]];

            for (const [x, y] of points) {
                const hit = document.elementFromPoint(x, y);

                if (!hit || !(owner.contains(hit))) {
                    faults.push(`${name} is covered at ${round(x)},${round(y)} by ${hit ? hit.className || hit.tagName : 'nothing'}`);
                    break;
                }
            }
        });
    };

    answers.forEach((node, index) => {
        reach(node, () => [node.getBoundingClientRect()], `answer ${index + 1}`);
        reach(node.querySelector('[data-answer-text]'), () => lines(node.querySelector('[data-answer-text]')), `text of answer ${index + 1}`, node);
    });

    if (open) {
        reach(find('[data-question-text]'), () => lines(find('[data-question-text]')), 'question', find('[data-question-text]').parentElement);

        if (shown(find('[data-picture-image]'))) {
            const image = find('[data-picture-image]');
            const place = find('[data-picture-box]');

            reach(image, () => [image.getBoundingClientRect()], 'picture', place);
            const ratio = image.offsetWidth / image.offsetHeight / (image.naturalWidth / image.naturalHeight);

            if (Math.abs(ratio - 1) > 0.03) {
                faults.push(`the picture is squeezed (${image.offsetWidth}x${image.offsetHeight})`);
            }
        }
    } else {
        if (answers.length) {
            faults.push('answers stay behind the notice');
        }

        all('[data-notice-title], [data-notice-text], [data-notice-time], [data-notice-action]').filter(shown).forEach((node) => reach(node, () => lines(node), `notice ${node.className}`));
    }

    reach(find('[data-clock]'), () => [find(shown(find('[data-clock-value]')) ? '[data-clock-value]' : '.og-clock__endless svg').getBoundingClientRect()], 'clock');
    all('.og-tool, .og-follow__choice').forEach((node, index) => reach(node, () => [node.getBoundingClientRect()], `control ${index + 1}`));

    if (still() !== before) {
        faults.push('scrolling the question moves the bar or the scores');
    }

    scrollers.forEach((node, index) => {
        node.scrollTop = kept[index];
    });

    const size = (node) => parseFloat(getComputedStyle(node).fontSize);
    const question = find('[data-question-text]');
    const stage = find('[data-stage]');
    const strip = stage.hasAttribute('data-strip') || getComputedStyle(find('.og-stage__arena')).display === 'none';
    const picture = find('[data-picture-box]');
    const mover = open && [find('[data-body]'), find('[data-side-box]'), question, find('[data-answers]')].find((node) => scrollerOf(node) === node);

    if (open && size(question) < 18 * scale) {
        faults.push(`question of ${size(question)} px`);
    }

    const stacked = (node) => node.matches('[data-watchers-count]') && getComputedStyle(node.parentElement).flexDirection === 'column';

    items.filter(({ text, node }) => text && node.tagName !== 'svg' && size(node) < least * (stacked(node) ? 1 : scale) - 0.01).forEach(({ name, node }) => faults.push(`${name} of ${size(node)} px`));
    answers.filter((node) => node.offsetHeight < (short ? 52 : 56)).forEach((node) => faults.push(`answer of ${node.offsetHeight} px`));
    all('.og-tool, .og-follow__choice').filter((node) => Math.min(node.offsetWidth, node.offsetHeight) < 44).forEach((node) => faults.push(`control of ${node.offsetWidth}x${node.offsetHeight}`));

    const verdict = find('[data-verdict]');
    const given = find('[data-answers]').getBoundingClientRect();
    const free = verdict.hasAttribute('data-above') ? given.top - question.getBoundingClientRect().bottom : find('[data-body]').getBoundingClientRect().bottom - given.bottom;

    if (shown(verdict) && free < 40) {
        faults.push('the sentence of the right answer stands where less than 40 px are free');
    }

    if (mover && !strip) {
        faults.push(`the question scrolls while the arena still takes ${stage.offsetHeight} px`);
    }

    all('.og-tool svg, .og-notice__icon svg, .og-answer__badge svg').filter(shown).forEach((node) => {
        const icon = node.getBoundingClientRect();
        const box = node.parentElement.getBoundingClientRect();

        if (icon.width > box.width * 0.8 || icon.height > box.height * 0.8) {
            faults.push(`an icon of ${round(icon.width)} px fills ${node.parentElement.className} of ${round(box.width)} px`);
        }
    });

    if (!strip) {
        const children = find('.og-arena__frame[data-frame="scene"]').getBoundingClientRect();
        const heads = children.top + children.height * EMPTY_TOP;
        const low = Math.max(...all('.og-plate').map((node) => node.getBoundingClientRect().bottom));

        if (heads < low) {
            faults.push(`the children stand ${round(low - heads)} px behind the scores`);
        }
    }

    for (const [node, name] of [[question, 'question'], ...answers.map((button, index) => [button.querySelector('[data-answer-text]'), `answer ${index + 1}`])]) {
        if (!open || narrow) {
            break;
        }

        const kind = node.style.overflowWrap;
        const high = node.offsetHeight;

        node.style.overflowWrap = 'normal';

        if (node.scrollWidth > node.clientWidth + 1 || node.offsetHeight < high - 1) {
            faults.push(`a word is broken in ${name}`);
        }

        node.style.overflowWrap = kind;
    }

    const rect = (node) => {
        const box = node.getBoundingClientRect();

        return [box.left, box.top, box.width, box.height].map(Math.round);
    };

    return {
        faults,
        stage: stage.offsetHeight,
        strip,
        picture: shown(picture) ? picture.offsetHeight : 0,
        scroll: mover ? mover.scrollHeight - mover.clientHeight : 0,
        question: Math.round(size(question)),
        text: answers.length ? Math.round(size(answers[0]) * 10) / 10 : 0,
        lines: Math.round(question.offsetHeight / (size(question) * 1.2)),
        inSight: all('[data-mark="right"]').filter(shown).every((node) => {
            const seenPart = clipped(node, node.getBoundingClientRect());
            const box = node.getBoundingClientRect();
            const room = clipped(node, { left: box.left, right: box.right, top: 0, bottom: window.innerHeight });

            return seenPart.bottom - seenPart.top >= Math.min(box.height, room.bottom - room.top) - 2;
        }),
        answers: answers.map((node) => node.offsetHeight),
        columns: new Set(answers.map((node) => node.offsetLeft)).size,
        places: {
            stage: rect(stage), panel: rect(find('[data-panel]')), question: rect(question), picture: rect(picture), answers: answers.map(rect), plates: all('.og-plate').map(rect), clock: rect(find('[data-clock]')),
        },
    };
}, options);

export const weak = (page) => page.evaluate(() => {
    const pen = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const paint = (color, below = [255, 255, 255]) => {
        pen.fillStyle = `rgb(${below.join()})`;
        pen.fillRect(0, 0, 1, 1);
        pen.fillStyle = color;
        pen.fillRect(0, 0, 1, 1);

        return [...pen.getImageData(0, 0, 1, 1).data].slice(0, 3);
    };
    const light = (color) => {
        const [red, green, blue] = color.map((value) => (value / 255 <= 0.04045 ? value / 255 / 12.92 : ((value / 255 + 0.055) / 1.055) ** 2.4));

        return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    };
    const contrast = (a, b) => (Math.max(light(a), light(b)) + 0.05) / (Math.min(light(a), light(b)) + 0.05);
    const ground = (node) => {
        const layers = [];

        for (let parent = node; parent; parent = parent.parentElement) {
            layers.unshift(getComputedStyle(parent).backgroundColor);
        }

        return layers.reduce((below, color) => paint(color, below), [255, 255, 255]);
    };
    const shown = (node) => node.checkVisibility({ visibilityProperty: true }) && !node.closest('[data-mark="pale"]');
    const found = [];

    for (const node of document.querySelectorAll('[data-clock-value], [data-set-name], [data-watchers-count], [data-score], [data-tag], [data-name], [data-role], [data-question-text], .og-answer__letter, [data-answer-text], [data-verdict], [data-notice-title], [data-notice-text], [data-notice-time], [data-notice-action], [data-turn-text], .og-follow__label, .og-follow__choice span')) {
        if (shown(node) && node.textContent.trim()) {
            const back = ground(node);
            const value = contrast(paint(getComputedStyle(node).color, back), back);

            if (value < 4.5) {
                found.push(`${node.className || Object.keys(node.dataset)} text ${value.toFixed(2)}`);
            }
        }
    }

    for (const node of document.querySelectorAll('.og-tool, button.og-answer')) {
        if (shown(node)) {
            const back = ground(node.parentElement);
            const value = contrast(paint(getComputedStyle(node).borderTopColor, back), back);

            if (value < 3) {
                found.push(`${node.className} border ${value.toFixed(2)}`);
            }
        }
    }

    for (const node of document.querySelectorAll('.og-answer__badge svg, .og-notice__icon svg, .og-tool svg, .og-turn svg')) {
        if (shown(node) && node.getBoundingClientRect().width) {
            const back = ground(node);
            const value = contrast(paint(getComputedStyle(node).color, back), back);

            if (value < 3) {
                found.push(`${node.parentElement.className} icon ${value.toFixed(2)}`);
            }
        }
    }

    return found;
});

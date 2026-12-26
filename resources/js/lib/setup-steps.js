const EDGE = 12;
const OPTIONS = 'input:not([disabled]), button:not([disabled])';

export function createSetupSteps(root, { path = [], alert = null, onStep = null } = {}) {
    const find = (name) => root?.querySelector(`[data-setup-${name}]`) ?? null;
    const named = (name) => new Map(Array.from(
        root?.querySelectorAll(`[data-setup-${name}]`) ?? [],
        (node) => [node.getAttribute(`data-setup-${name}`), node],
    ));
    const items = named('item');
    const steps = named('step');
    const scroller = find('scroll');
    const back = find('back');
    const next = find('next');
    const finish = find('finish');
    const note = find('note');
    let keys = path;
    let current = null;

    const buttonOf = (item) => item.querySelector('button');
    const opens = () => keys.filter((key) => steps.has(key));
    const beside = (offset) => opens()[opens().indexOf(current) + offset] ?? null;

    const render = () => {
        const at = keys.indexOf(current);
        const last = beside(1) === null;

        items.forEach((item, key) => {
            const position = keys.indexOf(key);
            const button = buttonOf(item);
            item.hidden = position === -1;
            item.dataset.state = position < at ? 'done' : 'ahead';
            button.disabled = position > at;
            button.removeAttribute('aria-current');

            if (position === at) {
                item.dataset.state = 'current';
                button.setAttribute('aria-current', 'step');
            }
        });
        steps.forEach((step, key) => {
            step.hidden = key !== current;
        });

        if (root) {
            root.dataset.setupAt = at === 0 ? 'first' : 'later';
        }

        [[back, beside(-1) === null], [next, last], [finish, ! last], [note, ! last]].forEach(([node, hidden]) => {
            if (node) {
                node.hidden = hidden;
            }
        });
    };

    const shownOptions = () => Array.from(steps.get(current)?.querySelectorAll(OPTIONS) ?? []).filter((node) => node.getClientRects().length > 0);
    const chosenOf = (options) => options.find((node) => node.checked || node.getAttribute('aria-pressed') === 'true') ?? options[0];
    const boxOf = (option) => (option.closest('label') ?? option).getBoundingClientRect();

    const reveal = (target) => {
        if (target && scroller) {
            const option = boxOf(target);
            const view = scroller.getBoundingClientRect();
            scroller.scrollTop += Math.min(Math.max(0, option.bottom + EDGE - view.bottom), option.top - view.top);
        }
    };

    const focusChosen = () => {
        const target = chosenOf(shownOptions());

        target?.focus({ preventScroll: true });
        reveal(target);
    };

    const keepOptionInView = () => {
        const options = shownOptions();
        const view = scroller.getBoundingClientRect();
        const whole = options.map(boxOf).some(({ top, bottom }) => top >= view.top - 1 && bottom <= view.bottom + 1);

        if (! whole) {
            reveal(chosenOf(options));
        }
    };

    const markMore = () => {
        root.toggleAttribute('data-setup-more', scroller.scrollTop + scroller.clientHeight < scroller.scrollHeight - 1);
    };

    const say = (message = '') => {
        if (alert) {
            alert.textContent = message;
            alert.hidden = ! message;
        }
    };

    const refuse = (message = '') => {
        say(message);
        [next, ...(finish?.querySelectorAll('button') ?? [])].forEach((button) => {
            if (button) {
                button.disabled = Boolean(message);
            }
        });
    };

    const go = (key, { focus = true } = {}) => {
        if (! opens().includes(key)) {
            return;
        }

        current = key;
        refuse();
        render();
        root?.removeAttribute('data-setup-pending');

        if (scroller) {
            scroller.scrollTop = 0;
        }

        onStep?.(key);

        if (focus) {
            focusChosen();
        }
    };

    if (scroller) {
        scroller.addEventListener('scroll', markMore, { passive: true });
        scroller.addEventListener('animationend', keepOptionInView);
        const watcher = new ResizeObserver(() => {
            keepOptionInView();
            markMore();
        });
        [scroller, ...steps.values()].forEach((node) => watcher.observe(node));
    }

    items.forEach((item, key) => buttonOf(item).addEventListener('click', () => go(key)));
    back?.addEventListener('click', () => go(beside(-1)));
    next?.addEventListener('click', () => go(beside(1)));

    root?.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.repeat || event.isComposing || ! event.target.matches('[data-setup-step] input')) {
            return;
        }

        event.preventDefault();
        const forward = beside(1) === null
            ? Array.from(finish?.querySelectorAll('button') ?? []).find((button) => ! button.hidden)
            : next;
        forward?.click();
    });

    return {
        get current() {
            return current;
        },
        get last() {
            return opens().at(-1) ?? null;
        },
        go,
        say,
        refuse,
        setPath(path) {
            keys = path;

            if (current !== null) {
                render();
            }
        },
    };
}

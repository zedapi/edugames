import { isUpright, layoutOf } from './layout.js';

const FACTORS = [1.35, 1.25, 1.15, 1.07, 1];
const MOST_AIR_PX = 16;
const LEAST_SCALE = 0.44;
const LEAST_PART = 0.78;
const SPARE_PX = 1;
const BOXES = '.ls-front, .ls-back, .ls-options button, .ls-options button > span, .ls-pair p, .ls-piece, .ls-basket button, .ls-formula, .ls-title, .sc-choice';
const STORIES = ['cover', 'think', 'finish'];
const GROUPS = '.ls-in, .ls-lines, .ls-steps, .ls-options';

const isSeen = (node) => node.getClientRects().length > 0;

const tallOf = ({ children }) => Math.max(...[...children].map((child) => child.offsetTop + child.offsetHeight)) - Math.min(...[...children].map((child) => child.offsetTop));

function spills(panel) {
    const card = panel.querySelector('.ls-card');
    const inner = card.querySelector('.ls-in') ?? card;
    const right = inner.getBoundingClientRect().right - parseFloat(getComputedStyle(inner).paddingRight);

    return [...panel.querySelectorAll(BOXES)].some((node) => isSeen(node)
        && (node.scrollWidth > node.clientWidth + SPARE_PX || (node.matches('.ls-front, .ls-back') && tallOf(node) > node.clientHeight + SPARE_PX)))
        || [...inner.querySelectorAll('*')].some((node) => !node.closest('svg, .ls-flip') && isSeen(node) && node.getBoundingClientRect().right > right + SPARE_PX);
}

const heightOf = (panel) => {
    const edges = [...panel.children].filter(isSeen).map((node) => node.getBoundingClientRect());

    return Math.max(...edges.map(({ bottom }) => bottom)) - Math.min(...edges.map(({ top }) => top));
};

function pictureHeights({ kind, panel }) {
    if (panel.parentElement.querySelector('.ls-table')) {
        return [9];
    }

    return STORIES.includes(kind) ? [9, 7, 3.4] : [7, 3.4, 2.2];
}

function quizStates({ whys, proof }) {
    const right = whys.findIndex((why) => why.closest('.ls-k-quiz').querySelectorAll('[data-option]')[Number(why.dataset.why)]?.dataset.right !== undefined);

    return whys.map((_, shown) => () => {
        whys.forEach((why, index) => {
            why.hidden = index !== shown;
        });
        proof?.classList.toggle('ls-later', shown !== right);
    });
}

function keepHidden({ whys, proof }) {
    const before = whys.map((why) => why.hidden);
    const later = proof?.classList.contains('ls-later');

    return () => {
        whys.forEach((why, index) => {
            why.hidden = before[index];
        });
        proof?.classList.toggle('ls-later', later);
    };
}

export function startFit(deck, bars) {
    const roomOf = () => Math.min(window.innerHeight, document.documentElement.clientHeight)
        - bars.reduce((sum, bar) => sum + bar.offsetHeight, 0);

    const grow = (slide, factor) => {
        slide.panel.style.setProperty('--grow', factor);
        slide.stage?.reserve();
        slide.work?.reserve?.();
    };

    const everyState = (slide, holds) => {
        if (slide.sort) {
            return slide.sort.rehearse(holds);
        }

        if (slide.kind !== 'quiz') {
            return holds();
        }

        const restore = keepHidden(slide);
        const all = quizStates(slide).every((show) => {
            show();

            return holds();
        });
        restore();

        return all;
    };

    const largest = (slide, holds) => FACTORS.find((factor) => {
        grow(slide, factor);

        return (factor === 1 || !spills(slide.panel)) && everyState(slide, holds);
    });

    const fitUpright = (slide, box) => {
        const room = roomOf();
        const left = () => room - box.getBoundingClientRect().height;
        const holds = () => left() >= -SPARE_PX;
        const draw = (height) => box.style.setProperty('--tall', height);
        const heights = pictureHeights(slide);
        let factor;
        let height = heights.find((one) => {
            draw(one);
            factor = largest(slide, holds);

            return factor !== undefined;
        });

        if (height === undefined) {
            factor = 1;
            height = heights.slice(1).find((one) => {
                draw(one);

                return slide.stage?.shrink(-left(), slide.work ? LEAST_SCALE : null, LEAST_PART);
            });
        }

        draw(height ?? heights.at(-1));

        const gaps = [...slide.panel.querySelectorAll(GROUPS)].reduce((sum, group) => sum + Math.max(0, [...group.children].filter(isSeen).length - 1), 0);
        let free = Infinity;
        everyState(slide, () => {
            free = Math.min(free, left());

            return true;
        });
        slide.stage?.loosen();
        slide.panel.style.setProperty('--air', `${Math.max(0, Math.min(MOST_AIR_PX * factor, Math.floor(free / Math.max(1, gaps))))}px`);
    };

    const fitWide = (slide) => {
        const { panel, stage } = slide;
        const isBuild = slide.kind === 'build';
        const least = isBuild ? (grow(slide, 1), stage?.scale() ?? 0) * 0.98 : 0;
        const factor = largest(slide, () => heightOf(panel) <= panel.clientHeight + SPARE_PX && (!isBuild || (stage?.scale() ?? 0) >= least)) ?? 1;
        grow(slide, factor);

        if (!isBuild) {
            stage?.stretch(panel.clientHeight - heightOf(panel));
        }
    };

    return (slide) => {
        if (window.matchMedia('print').matches) {
            return;
        }

        const box = slide.panel.parentElement;
        const layout = layoutOf();
        const key = `${layout} ${deck.clientWidth} ${box.clientWidth}`;

        if (slide.fitted === key || box.clientWidth === 0) {
            return;
        }

        slide.fitted = key;
        slide.panel.style.removeProperty('--air');
        slide.stage?.reset();
        box.style.removeProperty('--tall');
        box.classList.add('ls-sizing');
        box.classList.toggle('ls-opened', slide.sort === null);

        if (layout === 'low') {
            grow(slide, 1);
        } else if (isUpright()) {
            fitUpright(slide, box);
        } else {
            fitWide(slide);
        }

        box.classList.remove('ls-sizing', 'ls-opened');
    };
}

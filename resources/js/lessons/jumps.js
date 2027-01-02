import { calm } from './scenes/stage.js';

const APART_MS = 250;

export function startJumps(slide) {
    const jumps = [...slide.frame.querySelectorAll('[data-jump]')];
    const reached = [...slide.frame.querySelectorAll('[data-reach]')];

    const stops = slide.stepped.some((step) => step.dataset.at) ? slide.stepped.map((step) => Number(step.dataset.at ?? 0)) : null;

    return jumps.length === 0 ? null : (opened) => {
        const all = slide.kind !== 'steps' || opened >= slide.steps;
        const shown = opened === 0 && slide.kind !== 'mistake' ? 0 : all ? jumps.length : stops === null ? opened : Math.max(...stops.slice(0, opened));
        const made = jumps.filter((jump) => jump.classList.contains('ls-jumped')).length;
        jumps.forEach((jump, index) => {
            jump.style.transitionDelay = `${index >= made && index < shown && !calm() ? (index - made) * APART_MS : 0}ms`;
            jump.classList.toggle('ls-jumped', index < shown);
        });
        reached.forEach((number) => number.classList.toggle('ls-jumped', Number(number.dataset.reach) <= shown));
    };
}

import { sendInSession } from './send.js';

const METRICS = ['present', 'lock', 'unlock', 'finish', 'game', 'print'];
const ONCE = ['present', 'lock', 'finish'];

const counted = new Set();

export async function count(metric) {
    const url = document.querySelector('[data-lesson-event]')?.dataset.lessonEvent;

    if (!url || !METRICS.includes(metric) || counted.has(metric)) {
        return;
    }

    if (ONCE.includes(metric)) {
        counted.add(metric);
    }

    await sendInSession(url, { metric }, { keepalive: true }).catch(() => null);
}

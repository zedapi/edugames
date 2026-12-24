const RETRY_DELAY_MS = 3000;
const TASHKENT_OFFSET_MS = 5 * 60 * 60 * 1000;
const DAY_MS = 24 * 60 * 60 * 1000;
const TOTALS_KEY = 'home-cards-active';

export const VISIT_KEY = 'home-card-visit';

let pageTotals = null;

export function tashkentDay(at = Date.now()) {
    return new Date(at + TASHKENT_OFFSET_MS).toISOString().slice(0, 10).replaceAll('-', '');
}

export function nextDay(day) {
    const at = Date.UTC(Number(day.slice(0, 4)), Number(day.slice(4, 6)) - 1, Number(day.slice(6, 8)));

    return new Date(at + DAY_MS).toISOString().slice(0, 10).replaceAll('-', '');
}

export function randomId() {
    const bytes = new Uint8Array(16);

    globalThis.crypto.getRandomValues(bytes);

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
}

export function takeVisit() {
    try {
        const stored = sessionStorage.getItem(VISIT_KEY);

        sessionStorage.removeItem(VISIT_KEY);

        return JSON.parse(stored);
    } catch {
        return null;
    }
}

async function post(url, body) {
    try {
        return await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body,
        });
    } catch {
        return null;
    }
}

export async function sendEvents(url, context, events) {
    try {
        const body = JSON.stringify({ context, events });
        let response = await post(url, body);

        if (!response || response.status === 429 || response.status >= 500) {
            await new Promise((resolve) => setTimeout(resolve, RETRY_DELAY_MS));
            response = await post(url, body);
        }

        const answer = await response?.json();

        return answer && Object.hasOwn(answer, 'cohort') ? answer : null;
    } catch {
        return null;
    }
}

function emptyTotals(cohort) {
    return { day: tashkentDay(), cohort, ms: {}, sent: {} };
}

function readTotals() {
    let stored = pageTotals;

    if (stored === null) {
        try {
            stored = JSON.parse(localStorage.getItem(TOTALS_KEY));
        } catch {
            stored = null;
        }
    }

    const cohort = typeof stored?.cohort === 'string' ? stored.cohort : null;

    if (stored?.day !== tashkentDay() || !stored.ms || !stored.sent) {
        return emptyTotals(cohort);
    }

    return { day: stored.day, cohort, ms: stored.ms, sent: stored.sent };
}

function writeTotals(totals) {
    try {
        localStorage.setItem(TOTALS_KEY, JSON.stringify(totals));
        pageTotals = null;
    } catch {
        pageTotals = totals;
    }
}

export function adoptCohort(answer) {
    if (answer === null || answer.cohort === readTotals().cohort) {
        return false;
    }

    writeTotals(emptyTotals(answer.cohort));

    return true;
}

export function activeTotal(game) {
    const totals = readTotals();

    return { ms: Number(totals.ms[game]) || 0, sent: totals.sent[game] === true };
}

export function addActive(game, ms) {
    const totals = readTotals();

    totals.ms[game] = (Number(totals.ms[game]) || 0) + ms;
    writeTotals(totals);
}

export function setActiveSent(game) {
    const totals = readTotals();

    totals.sent[game] = true;
    writeTotals(totals);
}

export function clearActive(game) {
    const totals = readTotals();

    delete totals.ms[game];
    delete totals.sent[game];
    writeTotals(totals);
}

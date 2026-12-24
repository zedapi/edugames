import { VISIT_KEY, adoptCohort, nextDay, randomId, sendEvents, takeVisit, tashkentDay } from './lib/home-cards-events.js';

const SEEN_INTERVAL_MS = 2000;
const HALF = 0.5;

function watchCards(section) {
    const { homeCards: context, homeCardsDay: day, homeCardsUrl: url } = section.dataset;
    const lastClickDay = nextDay(day);
    const seen = new Set();
    const unsent = new Set();
    const unanswered = new Set();
    const visits = new Map();
    let exposed = false;
    let exposedAnswered = false;
    let timer = null;

    async function send(events) {
        const answer = await sendEvents(url, context, events);

        if (answer === null) {
            return;
        }

        adoptCohort(answer);

        events.forEach(({ event, slots }) => {
            exposedAnswered = exposedAnswered || event === 'exposed';
            slots?.forEach((slot) => unanswered.delete(slot));
        });
    }

    function expose() {
        if (!exposed) {
            exposed = true;
            send([{ event: 'exposed' }]);
        }
    }

    function flushSeen() {
        clearTimeout(timer);
        timer = null;

        if (unsent.size > 0) {
            const slots = [...unsent];

            unsent.clear();
            send([{ event: 'seen', slots }]);
        }
    }

    function see(slot) {
        if (seen.has(slot)) {
            return;
        }

        seen.add(slot);
        unsent.add(slot);
        unanswered.add(slot);
        timer ??= setTimeout(flushSeen, SEEN_INTERVAL_MS);
    }

    function visitFor(slot, plain) {
        if (!plain) {
            return randomId();
        }

        if (!visits.has(slot)) {
            visits.set(slot, randomId());
        }

        return visits.get(slot);
    }

    function open(link, event) {
        const slot = Number(link.dataset.homeCardSlot);
        const plain = !event.ctrlKey && !event.metaKey && !event.shiftKey;
        const visit = visitFor(slot, plain);

        if (plain && tashkentDay() <= lastClickDay) {
            try {
                sessionStorage.setItem(VISIT_KEY, JSON.stringify({
                    context,
                    path: new URL(link.href).pathname,
                    at: Date.now(),
                    visit,
                    slot,
                }));
            } catch {}
        }

        see(slot);
        clearTimeout(timer);
        timer = null;
        unsent.clear();
        exposed = true;
        send([
            ...(exposedAnswered ? [] : [{ event: 'exposed' }]),
            ...(unanswered.size > 0 ? [{ event: 'seen', slots: [...unanswered] }] : []),
            { event: 'click', slot, visit },
        ]);
    }

    const links = section.querySelectorAll('[data-home-card-slot]');

    links.forEach((link) => link.addEventListener('click', (event) => {
        try {
            open(link, event);
        } catch {}
    }));

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            takeVisit();
            visits.clear();
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            flushSeen();
        }
    });
    window.addEventListener('pagehide', flushSeen);

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(({ isIntersecting, intersectionRatio, target }) => {
            if (isIntersecting) {
                expose();
            }

            if (intersectionRatio >= HALF) {
                see(Number(target.dataset.homeCardSlot));
                observer.unobserve(target);
            }
        });
    }, { threshold: [0, HALF] });

    links.forEach((link) => observer.observe(link));
}

try {
    const section = document.querySelector('[data-home-cards]');

    if (section) {
        takeVisit();
        watchCards(section);
    }
} catch {}

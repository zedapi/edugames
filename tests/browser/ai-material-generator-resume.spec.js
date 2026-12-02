import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { BUILD_DIR, viteTags } from './support/play-page.mjs';

const FIXTURES = JSON.parse(readFileSync(new URL('./support/ai-material-generator-pages.fixture.json', import.meta.url), 'utf8'));

const ORIGIN = 'https://materials-harness.test';
const ATTEMPT_ID = '01JXRESUMEATTEMPT00000001';
const POLL_URL = `/api/v1/materials/attempts/${ATTEMPT_ID}`;
const VIEW_URL = '/uz/materials/crossword/00000000-0000-0000-0000-000000000000';
const STORAGE_KEY = 'materials.ai.attempt';
const SAVED_URL = '/uz/materials/saved';
const SAVED_LABEL = 'Saqlangan materiallar';
const REMOVED_MESSAGE = "Material tayyorlangan, lekin keyin Saqlangan materiallar bo'limidan o'chirilgan.";
const IN_FLIGHT_MESSAGE = "Bitta generatsiya allaqachon ketmoqda. Material tayyor bo'lgach Saqlangan materiallar bo'limida paydo bo'ladi; yangisini boshlashdan oldin kuting.";

const PAGES = {
    crossword: { url: '/uz/materials/crossword/create', generate: '/api/v1/materials/crossword/generate' },
    topic: { url: '/uz/materials/topic/create', generate: '/api/v1/materials/topic/generate' },
};

const ACCEPTED = {
    success: true,
    status: 'queued',
    attempt_id: ATTEMPT_ID,
    channel: `materials.attempt.${ATTEMPT_ID}`,
    poll_url: POLL_URL,
    poll_interval_ms: 500,
    max_wait_ms: 180000,
    timeout_message: 'Generatsiya juda uzoq davom etdi va toxtatildi.',
    message: 'Tayyorlanmoqda... bu sahifani ochiq qoldirishingiz mumkin.',
};

const COMPLETED = {
    success: true,
    status: 'completed',
    attempt_id: ATTEMPT_ID,
    message: 'Material tayyorlandi.',
    view_url: VIEW_URL,
    data: {
        metadata: { topic: 'Tabiat' },
        grid: {
            width: 6,
            height: 1,
            words: [{ word: 'TABIAT', clue: 'Atrof', x: 0, y: 0, direction: 'across', number: 1 }],
        },
        tasks: [{ type: 'short_answer', question: 'Tabiat nima?', answer: 'Atrof' }],
    },
};

// A resumed wait has no server message to show: the stored entry carries the poll url and
// the deadline, not the sentence, so the page falls back to its own waiting label.
const RESUMED_WAITING = 'Yaratilmoqda... bu sahifani ochiq qoldirishingiz mumkin.';

const attributeList = (attributes) => Object.entries(attributes)
    .map(([name, value]) => ` ${name}="${value.replace(/"/g, '&quot;')}"`)
    .join('');

// The shipped markup of the generator component, served with the real build assets: the
// instrument criterion 12 asks for proves the page, not a copy of its copy.
const harnessPage = (name) => {
    const page = FIXTURES[name];
    const open = page.ancestors.map(({ tag, attributes }) => `<${tag}${attributeList(attributes)}>`).join('');
    const close = [...page.ancestors].reverse().map(({ tag }) => `</${tag}>`).join('');

    return `<!doctype html><html${attributeList(page.html)}><head><meta charset="utf-8">
<meta name="viewport" content="${page.viewport}">
<meta name="csrf-token" content="harness-token">
<title>${name} harness</title>
${viteTags(page.entries)}
</head><body${attributeList(page.body)}>${open}${page.section}${close}${page.toasts}</body></html>`;
};

async function serve(page, name, state) {
    await page.addInitScript(() => {
        // The factory is wrapped before the module assigns it, so `init()` is counted
        // where it is called: a second binding of it is two calls, not two attributes.
        window.__initCalls = 0;

        for (const name of ['crosswordMaterial', 'topicMaterial']) {
            let factory = null;
            Object.defineProperty(window, name, {
                configurable: true,
                get: () => factory,
                set: (value) => {
                    factory = (...args) => {
                        const component = value(...args);
                        const init = component.init;
                        component.init = function (...rest) {
                            window.__initCalls += 1;

                            return init.apply(this, rest);
                        };

                        return component;
                    };
                },
            });
        }

        // Reverb is not reachable from the harness, so Echo is stubbed at the seam
        // `attempt.js` uses. Every subscription is recorded, including after a reload.
        window.__echo = { subscribed: [], left: [] };
        window.Echo = {
            private(channel) {
                window.__echo.subscribed.push(channel);

                return { listen: () => ({ listen: () => {} }) };
            },
            leave(channel) {
                window.__echo.left.push(channel);
            },
        };
    });

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === PAGES[name].url) {
            return route.fulfill({ contentType: 'text/html', body: harnessPage(name) });
        }

        if (pathname.startsWith('/build/')) {
            const file = path.join(BUILD_DIR, pathname.slice('/build/'.length));

            if (!existsSync(file)) {
                return route.fulfill({ status: 404, body: '' });
            }

            return route.fulfill({
                contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript',
                body: readFileSync(file, 'utf8'),
            });
        }

        if (pathname === PAGES[name].generate) {
            state.dispatches.push(request.method());

            return route.fulfill({ contentType: 'application/json', body: JSON.stringify(ACCEPTED) });
        }

        if (pathname === POLL_URL) {
            const scripted = state.next();
            state.polls.push(scripted);

            return route.fulfill({
                contentType: 'application/json',
                body: JSON.stringify(scripted === 'completed' ? COMPLETED : { ...ACCEPTED, status: 'queued' }),
            });
        }

        if (pathname === VIEW_URL) {
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><body><p id="saved">saved material</p></body></html>' });
        }

        return route.fulfill({ status: 404, contentType: 'application/json', body: '{}' });
    });
}

async function startGeneration(page, name) {
    await page.waitForFunction(() => Boolean(window.Alpine));
    await page.evaluate((component) => {
        const section = document.querySelector(`section[x-data^="${component}("]`);
        const data = window.Alpine.$data(section);

        if (component === 'crosswordMaterial') {
            data.form.topic = 'Tabiat';
            data.generate();

            return;
        }

        data.form.grade_id = data.catalog.grades?.[0]?.id ?? 1;
        data.form.topic_name = 'Tabiat';
        data.form.language = data.languages?.[0]?.code ?? 'uz';
        data.activeStep = 5;
        data.generate(true);
    }, name === 'crossword' ? 'crosswordMaterial' : 'topicMaterial');
}

// The chain of ancestor opacities the composited pixel carries: `getComputedStyle` on the
// node alone cannot see a dimmed ancestor, which is how UI-03 reached production.
const compositedOpacity = (page, selector) => page.evaluate((target) => {
    let node = document.querySelector(target);
    let opacity = 1;

    while (node && node !== document.documentElement) {
        opacity *= Number(window.getComputedStyle(node).opacity);
        node = node.parentElement;
    }

    return opacity;
}, selector);

// The toast the page pushed, read as the store holds it: the tone, the sentence, how long
// it lives and the section link it carries are four separate claims about one outcome.
const toastItems = (page) => page.evaluate(() => (window.Alpine.store('toasts').items || []).map((item) => ({
    type: item.type,
    message: item.message,
    duration: item.duration,
    action: item.action ? { label: item.action.label, url: item.action.url } : null,
})));

// What the teacher actually sees after a paid generation ends: an inline notice in the page
// flow, not an overlay. UI-01 of 2026-11-26: the sticky overlay covered the field she retypes.
const outcomeCard = (page) => page.evaluate(() => {
    const node = document.querySelector('.material-outcome');

    if (!node || node.offsetParent === null) {
        return null;
    }

    const link = node.querySelector('a');
    const shown = link && link.offsetParent !== null;

    return {
        message: (node.querySelector('p')?.textContent || '').trim(),
        label: shown ? (link.textContent || '').trim() : null,
        url: shown ? link.getAttribute('href') : null,
    };
});

// The sentence the resumed wait must state is the one the page itself carries, in the page's
// own locale - never the copy frozen into session storage when the attempt was accepted
// (UI-02, 2026-11-26).
const pageLabel = (page, name, key) => page.evaluate(
    ([factory, label]) => window.Alpine.$data(document.querySelector(`section[x-data^="${factory}("]`)).labels[label],
    [name === 'crossword' ? 'crosswordMaterial' : 'topicMaterial', key],
);

// The play states of the animations the element actually runs, not the declaration that
// asks for them: a rule that never matched returns an empty list.
const markAnimations = (page, selector) => page.evaluate((target) => {
    const node = document.querySelector(target);

    return node ? node.getAnimations().map((animation) => animation.playState) : null;
}, selector);

// What a real pointer at the control's centre reaches. A `disabled` button is still hit
// tested; an ancestor with `pointer-events: none` is what takes the whole step out.
const hitAtCentre = (page, selector) => page.evaluate((target) => {
    const node = document.querySelector(target);
    const box = node.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

    return {
        isTarget: hit === node,
        insideBusyStep: Boolean(hit?.closest('section.topic-panel__step.is-busy')),
    };
}, selector);

// Focus is the tab order's own channel: a disabled control cannot take it, so the active
// element stays where it was however hard the page asks.
const canFocus = (page, selector, at = 0) => page.evaluate(([target, index]) => {
    const nodes = document.querySelectorAll(target);
    const node = index < 0 ? nodes[nodes.length + index] : nodes[index];

    node.focus();

    return document.activeElement === node;
}, [selector, at]);

const topicState = (page) => page.evaluate(() => {
    const data = window.Alpine.$data(document.querySelector('section[x-data^="topicMaterial("]'));

    return { activeStep: data.activeStep, gradeLabel: data.form.grade_label, gradeId: String(data.form.grade_id), busy: data.busy };
});

// The rest of the same enumerated seam: every other field a step body writes and every
// picker a step body opens, read from the module the step bodies call.
const topicSeamState = (page) => page.evaluate(() => {
    const data = window.Alpine.$data(document.querySelector('section[x-data^="topicMaterial("]'));

    return {
        gradeId: String(data.form.grade_id),
        gradeLabel: data.form.grade_label,
        subjectName: data.form.subject_name,
        topicName: data.form.topic_name,
        difficulty: data.form.difficulty,
        language: data.form.language,
        activeStep: data.activeStep,
        topicModalOpen: data.topicModalOpen,
        topicCreateMode: data.topicCreateMode,
        languageModalOpen: data.languageModalOpen,
        taskCounts: JSON.stringify(data.taskCounts),
        taskCount: data.form.task_count,
    };
});

test.describe('the AI generator pages', () => {
    test('the crossword waiting state survives a reload and re-subscribes to the same attempt', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await page.waitForFunction(() => Boolean(window.Alpine));

        const waiting = page.locator('p[role="status"][aria-live="polite"]');
        await expect(waiting).toBeHidden();

        await startGeneration(page, 'crossword');

        await expect(waiting).toBeVisible();
        expect(await page.evaluate(() => window.__initCalls)).toBe(1);
        await expect(waiting).toHaveText(ACCEPTED.message);
        // Nothing was pending on this load, so the resume must stay silent.
        expect(await page.evaluate(() => (window.Alpine.store('toasts').items || []).length)).toBe(0);
        await expect(page.locator('button.crossword-create-submit')).toBeDisabled();
        // UI-06: a material in flight owns the whole form column, not only the submit.
        await expect(page.locator('#crossword-topic')).toBeDisabled();
        await expect(page.locator('aside input[type="range"]')).toBeDisabled();
        // UI-06: the controls the custom-word toggle hides belong to the column too.
        await page.evaluate(() => {
            const data = window.Alpine.$data(document.querySelector('section[x-data^="crosswordMaterial("]'));
            data.customWordFormOpen = true;
            // A filled draft, or the add button's own empty-draft clause hides the wait.
            data.customDraft = { word: 'OLMA', clue: 'Meva' };
            data.form.custom_words = [{ word: 'TABIAT', clue: 'Atrof' }];
        });
        await expect(page.locator('label.material-switch-card input[type="checkbox"]')).toBeDisabled();
        await expect(page.locator('.crossword-custom-builder input').first()).toBeDisabled();
        await expect(page.locator('.crossword-custom-builder input').last()).toBeDisabled();
        await expect(page.locator('.crossword-custom-builder button')).toBeDisabled();
        await expect(page.locator('.crossword-custom-item button')).toBeDisabled();
        // UI-09: one mark and one size for the waiting state on both generators.
        await expect(waiting.locator('svg')).toHaveCount(1);
        expect(await page.evaluate(() => window.getComputedStyle(document.querySelector('p[role="status"][aria-live="polite"]')).fontSize)).toBe('14px');
        // UI-08: one liveness convention — the mark of the waiting sentence runs on both pages.
        expect(await markAnimations(page, 'p[role="status"][aria-live="polite"] .material-wait__mark')).toEqual(['running']);
        // …and it yields to a reduced-motion preference instead of pulsing through it.
        await page.emulateMedia({ reducedMotion: 'reduce' });
        expect(await markAnimations(page, 'p[role="status"][aria-live="polite"] .material-wait__mark')).toEqual([]);
        await page.emulateMedia({ reducedMotion: null });
        expect(await page.evaluate(() => window.__echo.subscribed)).toEqual([`materials.attempt.${ATTEMPT_ID}`]);
        expect(await page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).toContain(ATTEMPT_ID);

        // The reload is the criterion: nothing is re-seeded, the page resumes from what it
        // stored itself, shows the waiting state again and subscribes again.
        await page.reload();
        await page.waitForFunction(() => Boolean(window.Alpine));

        await expect(waiting).toBeVisible();
        // UI-07: one verb per state — the resumed sentence and the button say the same word.
        await expect(waiting).toHaveText(RESUMED_WAITING);
        await expect(page.locator('button.crossword-create-submit .crossword-create-submit__content').last()).toContainText(RESUMED_WAITING.split('...')[0]);
        await expect(page.locator('button.crossword-create-submit')).toBeDisabled();
        await expect.poll(() => page.evaluate(() => window.__echo.subscribed)).toEqual([`materials.attempt.${ATTEMPT_ID}`]);
        // The resumed wait is one poll of the stored attempt, never a second dispatch.
        expect(state.dispatches).toEqual(['POST']);

        state.answer = 'completed';
        await page.waitForURL(`${ORIGIN}${VIEW_URL}`);
        await expect(page.locator('#saved')).toBeVisible();
    });

    test('the topic waiting state keeps the step nav shut and the sentence undimmed', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'topic', state);

        await page.goto(`${ORIGIN}${PAGES.topic.url}`);
        await startGeneration(page, 'topic');

        const busy = page.locator('.topic-panel__busy');
        await expect(busy).toBeVisible();
        expect(await page.evaluate(() => window.__initCalls)).toBe(1);
        await expect(busy).toContainText(ACCEPTED.message);
        expect(await page.evaluate(() => (window.Alpine.store('toasts').items || []).length)).toBe(0);

        // UI-08: the generate button reports the wait to assistive technology.
        await expect(page.locator('.topic-settings__actions button.topic-btn--primary')).toHaveAttribute('aria-busy', 'true');
        // UI-09: the same mark and the same size as the crossword sentence.
        await expect(busy.locator('svg')).toHaveCount(1);
        expect(await page.evaluate(() => window.getComputedStyle(document.querySelector('.topic-panel__busy')).fontSize)).toBe('14px');
        // UI-08: the same running mark as the crossword wait, not a static glyph.
        expect(await markAnimations(page, '.topic-panel__busy .material-wait__mark')).toEqual(['running']);

        // UI-01: every step button refuses while a paid generation is in flight, and the
        // one live region cannot be navigated away from.
        const steps = page.locator('nav.topic-steps button.topic-step');
        await expect(steps).toHaveCount(5);

        for (const step of await steps.all()) {
            await expect(step).toBeDisabled();
        }

        await page.evaluate(() => {
            const section = document.querySelector('section[x-data^="topicMaterial("]');
            window.Alpine.$data(section).openStep(3);
        });

        expect(await page.evaluate(() => {
            const section = document.querySelector('section[x-data^="topicMaterial("]');

            return window.Alpine.$data(section).activeStep;
        })).toBe(5);
        await expect(busy).toBeVisible();

        // UI-03: the dim that marks the step disabled must not reach the sentence.
        expect(await compositedOpacity(page, '.topic-panel__busy')).toBe(1);
        expect(await compositedOpacity(page, 'section.topic-panel__step:nth-of-type(5).is-busy .topic-panel__head')).toBeCloseTo(0.6, 2);

        // UI-01: the dim stops the mouse and not the keyboard, so the difficulty chip the
        // busy step still shows refuses the write itself.
        const chip = page.locator('.topic-chip').last();
        await expect(chip).toBeVisible();
        await expect(chip).toBeDisabled();
        // UI-05: what `:disabled` buys on its own — the chip cannot take focus, so it is
        // out of the tab order and no keypress can reach the write behind it.
        expect(await canFocus(page, '.topic-chip', -1)).toBe(false);
        await chip.evaluate((node) => node.focus());
        await page.keyboard.press('Enter');

        expect((await topicSeamState(page)).difficulty).toBe('mixed');

        // UI-06: the two writers of `form.task_count`. The reset button carries no other
        // clause, so its `:disabled` is the busy state alone; the stepper is asked about the
        // one direction the counts still allow, so its own range clause cannot stand in.
        const reset = page.locator('.topic-settings__actions button.topic-btn:not(.topic-btn--primary)');
        await expect(reset).toBeDisabled();
        expect(await canFocus(page, '.topic-settings__actions button.topic-btn:not(.topic-btn--primary)')).toBe(false);

        const steppers = await page.evaluate(() => {
            const data = window.Alpine.$data(document.querySelector('section[x-data^="topicMaterial("]'));
            const buttons = [...document.querySelectorAll('.topic-counter__stepper button')];
            const rows = [...document.querySelectorAll('.topic-counter')];
            const allowed = [];

            Object.keys(data.taskCounts).forEach((type) => {
                const row = rows.find((node) => node.outerHTML.includes(`'${type}'`) || node.outerHTML.includes(`"${type}"`));

                if (!row) return;

                const pair = [...row.querySelectorAll('.topic-counter__stepper button')];

                if (data.canDecreaseTaskCount(type)) allowed.push(buttons.indexOf(pair[0]));
                if (data.canIncreaseTaskCount(type)) allowed.push(buttons.indexOf(pair[1]));
            });

            return allowed;
        });

        // Both directions, wherever the counter's own range still allows one: otherwise the
        // range clause stands in for the busy clause and the row proves nothing.
        expect(steppers.length).toBeGreaterThanOrEqual(2);

        for (const index of steppers) {
            await expect(page.locator('.topic-counter__stepper button').nth(index), `stepper ${index}`).toBeDisabled();
            expect(await canFocus(page, '.topic-counter__stepper button', index), `stepper ${index} focus`).toBe(false);
        }


        await page.reload();
        await page.waitForFunction(() => Boolean(window.Alpine));

        await expect(busy).toBeVisible();
        await expect.poll(() => page.evaluate(() => window.__echo.subscribed)).toEqual([`materials.attempt.${ATTEMPT_ID}`]);
    });

    test('a resumed topic wait refuses the step-1 field the reload reopens', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'topic', state);

        await page.goto(`${ORIGIN}${PAGES.topic.url}`);
        await startGeneration(page, 'topic');
        await expect(page.locator('.topic-panel__busy')).toBeVisible();

        await page.reload();
        await page.waitForFunction(() => Boolean(window.Alpine));
        await expect(page.locator('.topic-panel__busy')).toBeVisible();

        // The reload reopens the wizard at step 1, so the step body is the door the nav
        // no longer is: nothing here may re-pick a field for a generation already paid for.
        await expect.poll(() => topicState(page)).toEqual({ activeStep: 1, gradeLabel: '', gradeId: '', busy: true });

        const pill = page.locator('.topic-grade-pill').first();
        await expect(pill).toBeVisible();
        // UI-01: the dim holds the mouse, the disabled attribute is what assistive
        // technology reads and what takes the control out of the tab order.
        await expect(pill).toBeDisabled();
        // UI-05: what the disabled attribute buys on its own — the pill cannot take focus,
        // so it is gone from the tab order whatever the module behind it would have done.
        expect(await canFocus(page, '.topic-grade-pill')).toBe(false);
        // UI-05: and what `.is-busy`'s pointer-events buys on its own — a real pointer at
        // the pill's centre reaches neither the pill nor anything in the busy step.
        expect(await hitAtCentre(page, '.topic-grade-pill')).toEqual({ isTarget: false, insideBusyStep: false });
        expect(await compositedOpacity(page, 'section.topic-panel__step:nth-of-type(1).is-busy .topic-panel__head')).toBeCloseTo(0.6, 2);
        await pill.click({ force: true });

        expect(await topicState(page)).toEqual({ activeStep: 1, gradeLabel: '', gradeId: '', busy: true });

        // The dim cannot cover the keyboard, so the field itself is refused in the module:
        // `activeStep` alone would hold while the grade behind the paid generation moved.
        await pill.evaluate((node) => node.focus());
        await page.keyboard.press('Enter');

        expect(await topicState(page)).toEqual({ activeStep: 1, gradeLabel: '', gradeId: '', busy: true });
        await expect(page.locator('.topic-panel__busy')).toBeVisible();

        // The siblings of that branch: the reload hid steps 2-5, so each remaining writer
        // and each picker is asked through the module the step bodies call.
        // The counts are moved off their defaults first: a reset that fires is only
        // observable against a value the defaults do not already hold (retro-74).
        const counted = await page.evaluate(() => {
            const data = window.Alpine.$data(document.querySelector('section[x-data^="topicMaterial("]'));
            data.form.grade_id = 4;
            data.form.subject_id = 9;

            const type = Object.keys(data.taskCounts).find((key) => Number(data.taskCounts[key] || 0) > 0);
            data.taskCounts[type] = Number(data.taskCounts[type]) + 1;
            data.form.task_count = data.totalTasks();

            return { type, defaults: JSON.stringify(data.defaultTaskCounts) };
        });

        expect(counted.type).toBeTruthy();
        expect((await topicSeamState(page)).taskCounts).not.toBe(counted.defaults);

        const seam = await topicSeamState(page);

        await page.evaluate((type) => {
            const data = window.Alpine.$data(document.querySelector('section[x-data^="topicMaterial("]'));
            data.chooseGrade({ id: 7, label: '7-sinf' });
            data.chooseSubject({ id: 9, label: 'Matematika' });
            data.openTopicPicker();
            data.openLanguageModal();
            data.chooseDifficulty('hard');
            data.chooseLanguage('xx');
            data.chooseTopic({ id: 11, label: 'Kasrlar' });
            data.openTopicCreate('Yangi mavzu');
            data.confirmTopicSearch();
            data.completeStep(4);
            data.changeTaskCount(type, -1);
            data.resetTaskCounts();
        }, counted.type);

        expect(await topicSeamState(page)).toEqual(seam);
    });

    test('a completed attempt whose material was deleted is not reported as a timeout', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        await page.context().route(`${ORIGIN}${POLL_URL}`, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                success: true,
                status: 'superseded',
                attempt_id: ATTEMPT_ID,
                timeout_message: ACCEPTED.timeout_message,
                message: REMOVED_MESSAGE,
            }),
        }));

        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await startGeneration(page, 'crossword');

        // The teacher reads what happened, not an invitation to pay for a second generation.
        // UI-10: an informational tone, because nothing failed and nothing is owed a retry.
        // UI-02: and the section it names is the one the navigation names, carried as a link.
        await expect.poll(() => outcomeCard(page)).toEqual({
            message: REMOVED_MESSAGE,
            label: SAVED_LABEL,
            url: SAVED_URL,
        });
        // Nothing is pushed into the overlay layer any more, so nothing can cover the
        // field she has to retype (UI-01, 2026-11-26).
        expect(await toastItems(page)).toEqual([]);

        const link = page.locator('.material-outcome a');
        await expect(link).toHaveText(SAVED_LABEL);
        await expect(link).toHaveAttribute('href', SAVED_URL);
        expect(await page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).toBeNull();
    });

    test('a refused generation arrives as news with the section link, not on the error rail', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        // The one-in-flight refusal: a 429 is the only thing on the wire that says nothing
        // ran and nothing was charged, and `jsonFetch` throws a plain `Error`.
        await page.context().route(`${ORIGIN}${PAGES.crossword.generate}`, (route) => route.fulfill({
            status: 429,
            contentType: 'application/json',
            body: JSON.stringify({ success: false, message: IN_FLIGHT_MESSAGE }),
        }));

        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await startGeneration(page, 'crossword');

        // UI-03: toned from the refusal code, not from the exception class.
        await expect.poll(() => outcomeCard(page)).toEqual({
            message: IN_FLIGHT_MESSAGE,
            label: SAVED_LABEL,
            url: SAVED_URL,
        });
        // Nothing is pushed into the overlay layer any more, so nothing can cover the
        // field she has to retype (UI-01, 2026-11-26).
        expect(await toastItems(page)).toEqual([]);

        const card = page.locator('.material-outcome');
        await expect(card).toHaveClass(/bg-brand-50/);
        await expect(card).not.toHaveClass(/bg-error-50/);
        await expect(page.locator('.material-outcome a')).toHaveAttribute('href', SAVED_URL);
        // Nothing was accepted, so nothing is stored to resume.
        expect(await page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).toBeNull();
    });

    for (const name of ['crossword', 'topic']) {
    test(`the stored ${name} attempt carries the teacher the page was rendered for`, async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, name, state);

        await page.context().route(`${ORIGIN}${PAGES[name].generate}`, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({ ...ACCEPTED, poll_interval_ms: 60000, max_wait_ms: 600000 }),
        }));

        await page.goto(`${ORIGIN}${PAGES[name].url}`);

        // The value the server rendered into the component, read from the page itself.
        const factory = name === 'crossword' ? 'crosswordMaterial' : 'topicMaterial';
        const owner = await page.evaluate((f) => window.Alpine.$data(document.querySelector(`section[x-data^="${f}("]`)).owner, factory);

        expect(owner).toBeTruthy();

        await startGeneration(page, name);
        await expect.poll(() => page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).not.toBeNull();

        // UI-02 of 2026-11-26-ui-ux-02: the guard was inert on the shipped page because the
        // component never read the value the blade rendered, so every entry was owned by ''.
        const stored = await page.evaluate((key) => JSON.parse(window.sessionStorage.getItem(key)), STORAGE_KEY);
        expect(stored.owner).toBe(owner);
        expect(stored.owner).not.toBe('');

        // And the real resume path refuses an entry another teacher left in this tab: she
        // reloads, nothing is polled on her behalf and no card promises her a material.
        await page.evaluate((key) => {
            const entry = JSON.parse(window.sessionStorage.getItem(key));
            window.sessionStorage.setItem(key, JSON.stringify({ ...entry, owner: '874231' }));
        }, STORAGE_KEY);

        const polledBefore = state.polls.length;
        await page.reload();
        await page.waitForFunction(() => Boolean(window.Alpine));
        await page.waitForTimeout(1200);

        expect(state.polls.length).toBe(polledBefore);
        expect(await outcomeCard(page)).toBeNull();
    });
    }

    test('the outcome notice leaves the field she has to retype clickable', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        await page.context().route(`${ORIGIN}${PAGES.crossword.generate}`, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({ ...ACCEPTED, poll_interval_ms: 300, max_wait_ms: 900 }),
        }));

        // The narrowest phone the page supports, where the card used to cover y=84..314 and
        // the topic field with it (UI-01, 2026-11-26).
        await page.setViewportSize({ width: 320, height: 568 });
        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await startGeneration(page, 'crossword');

        const notice = page.locator('.material-outcome');
        await expect(notice).toBeVisible();

        // What the browser itself would hand the pointer at the field's own centre.
        const owner = await page.evaluate(() => {
            const field = document.querySelector('#crossword-topic');
            const box = field.getBoundingClientRect();
            const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

            return { id: hit?.id || '', inNotice: Boolean(hit?.closest('.material-outcome')) };
        });

        expect(owner).toEqual({ id: 'crossword-topic', inNotice: false });

        // And a real mouse click with real typing, not a component call.
        await page.locator('#crossword-topic').click();
        await page.keyboard.press('End');
        await page.keyboard.type(' va suv');
        expect(await page.evaluate(() => window.Alpine.$data(document.querySelector('section[x-data^="crosswordMaterial("]')).form.topic)).toBe('Tabiat va suv');

        // She retyped without dismissing the only statement of what her paid generation did.
        await expect(notice).toBeVisible();
    });

    for (const name of ['crossword', 'topic']) {
    test(`the ${name} outcome notice is on screen even when she scrolled away during the wait`, async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, name, state);

        await page.context().route(`${ORIGIN}${PAGES[name].generate}`, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({ ...ACCEPTED, poll_interval_ms: 300, max_wait_ms: 900 }),
        }));

        await page.setViewportSize({ width: 320, height: 568 });
        await page.goto(`${ORIGIN}${PAGES[name].url}`);

        // A wait runs for minutes and she reads the rest of the page meanwhile.
        await page.evaluate(() => {
            const scroller = document.querySelector('.app-shell-main') || document.scrollingElement;
            scroller.scrollTop = scroller.scrollHeight;
        });

        await startGeneration(page, name);
        await expect(page.locator('.material-outcome')).toBeVisible();

        // UI-01 of `-ui-ux-02`: the notice sat above the scroller's visible box, so the only
        // statement of her paid generation's fate was off screen and nothing brought it back.
        // UI-01 of `-ui-ux-03`: it then landed flush with the scroll port's top edge, which the
        // sticky header covers. The clearance now comes from the repository's own rule
        // (`resources/css/app.css`, the `.builder-anchor` block), and this harness renders no
        // header, so whether it is actually clear is measured on the real page, not here.
        // UI-02 of `-ui-ux-03`: and it must not take focus, which cost her two keystrokes.
        const seen = await page.evaluate(() => {
            const node = document.querySelector('.material-outcome');
            const box = node.getBoundingClientRect();

            return {
                onScreen: box.bottom > 0 && box.top < window.innerHeight,
                focused: document.activeElement === node,
            };
        });

        expect(seen).toEqual({ onScreen: true, focused: false });
    });
    }

    test('the outcome notice waits for the close button instead of erasing itself', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        await page.context().route(`${ORIGIN}${PAGES.crossword.generate}`, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({ ...ACCEPTED, poll_interval_ms: 300, max_wait_ms: 1200 }),
        }));

        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await startGeneration(page, 'crossword');

        // The harness sentence does not name the section, so the link rides along only
        // when the copy does: the other direction of the same rule.
        const waitEnded = await pageLabel(page, 'crossword', 'aiWaitEnded');

        expect(waitEnded).toBeTruthy();
        expect(waitEnded).not.toBe(ACCEPTED.timeout_message);
        await expect.poll(() => outcomeCard(page)).toEqual({
            message: waitEnded,
            label: SAVED_LABEL,
            url: SAVED_URL,
        });
        // Nothing is pushed into the overlay layer any more, so nothing can cover the
        // field she has to retype (UI-01, 2026-11-26).
        expect(await toastItems(page)).toEqual([]);

        const card = page.locator('.material-outcome');
        await expect(card).toBeVisible();
        await expect(page.locator('.edugames-toast-progress')).toBeHidden();

        // UI-04: the wizard is back at step 1 and empty, and no other surface states the
        // outcome, so the only sentence that does outlives the store's own default.
        expect(await page.evaluate(() => window.Alpine.store('toasts').defaultDuration)).toBe(8000);
        await page.waitForTimeout(8600);
        await expect(card).toBeVisible();
        await expect(card).toContainText(waitEnded);

        await page.locator('.material-outcome button').click();
        await expect(card).toBeHidden();
    });

    for (const name of ['crossword', 'topic']) {
        test(`a dropped connection states the ${name} outcome in her own language`, async ({ page }) => {
            const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
            await serve(page, name, state);

            // A rejected `fetch()` carries the browser's English `Failed to fetch` in
            // `error.message`, and the outcome toast no longer erases itself, so the one
            // thing that states the fate of a paid generation is localized copy (retro-39).
            await page.context().route(`${ORIGIN}${PAGES[name].generate}`, (route) => route.abort('failed'));

            await page.goto(`${ORIGIN}${PAGES[name].url}`);
            await startGeneration(page, name);

            const component = name === 'crossword' ? 'crosswordMaterial' : 'topicMaterial';
            const aiFailed = await page.evaluate((factory) => window.Alpine.$data(document.querySelector(`section[x-data^="${factory}("]`)).labels.aiFailed, component);

            expect(aiFailed).toBeTruthy();
            await expect.poll(() => outcomeCard(page)).toEqual({
            message: aiFailed,
            label: null,
            url: null,
        });
        // Nothing is pushed into the overlay layer any more, so nothing can cover the
        // field she has to retype (UI-01, 2026-11-26).
        expect(await toastItems(page)).toEqual([]);
            await expect(page.locator('.material-outcome')).not.toContainText('Failed to fetch');
        });
    }

    test('an attempt the page can no longer read ends the wait as news, not as a failure', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        await page.context().route(`${ORIGIN}${POLL_URL}`, (route) => route.fulfill({
            status: 404,
            contentType: 'application/json',
            body: JSON.stringify({ message: 'Resource not found.' }),
        }));

        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await startGeneration(page, 'crossword');

        // UI-03: the sentence says nothing failed, so it may not arrive on the error rail.
        const waitEnded = await pageLabel(page, 'crossword', 'aiWaitEnded');

        expect(waitEnded).toBeTruthy();
        expect(waitEnded).not.toBe(ACCEPTED.timeout_message);
        await expect.poll(() => outcomeCard(page)).toEqual({
            message: waitEnded,
            label: SAVED_LABEL,
            url: SAVED_URL,
        });
        // The outcome is stated in the page's own flow; the overlay layer stays empty.
        expect(await toastItems(page)).toEqual([]);
        expect(await page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).toBeNull();
    });

    test('a wait that runs past its deadline ends as news, not as a failure', async ({ page }) => {
        const state = { dispatches: [], polls: [], answer: 'queued', next: () => state.answer };
        await serve(page, 'crossword', state);

        await page.context().route(`${ORIGIN}${PAGES.crossword.generate}`, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({ ...ACCEPTED, poll_interval_ms: 300, max_wait_ms: 1200 }),
        }));

        await page.goto(`${ORIGIN}${PAGES.crossword.url}`);
        await startGeneration(page, 'crossword');

        const waitEnded = await pageLabel(page, 'crossword', 'aiWaitEnded');

        expect(waitEnded).toBeTruthy();
        expect(waitEnded).not.toBe(ACCEPTED.timeout_message);
        await expect.poll(() => outcomeCard(page)).toEqual({
            message: waitEnded,
            label: SAVED_LABEL,
            url: SAVED_URL,
        });
        // The outcome is stated in the page's own flow; the overlay layer stays empty.
        expect(await toastItems(page)).toEqual([]);
        expect(await page.evaluate((key) => window.sessionStorage.getItem(key), STORAGE_KEY)).toBeNull();
    });
});

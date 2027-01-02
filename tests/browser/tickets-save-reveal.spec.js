import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const JS_ROOT = path.resolve(HERE, '../../resources/js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const FORM_PARTIAL = path.resolve(HERE, '../../resources/views/pages/games/partials/tickets-form.blade.php');
const ORIGIN = 'https://tickets-reveal-harness.test';

function formAttributes() {
    const source = readFileSync(FORM_PARTIAL, 'utf8');

    for (const attribute of ['novalidate', '@submit="prepareForSubmit($event)"', '@keydown.enter="guardImplicitSubmit($event)"']) {
        if (!source.includes(attribute)) {
            throw new Error(`tickets form is missing ${attribute}`);
        }
    }

    return 'novalidate @submit="prepareForSubmit($event)" @keydown.enter="guardImplicitSubmit($event)"';
}

function footerMarkup(label) {
    const footer = readFileSync(FORM_PARTIAL, 'utf8').match(/<x-games\.builder-footer>([\s\S]*?)<\/x-games\.builder-footer>/);

    if (!footer) {
        throw new Error('the footer was not found in tickets-form.blade.php');
    }

    return footer[1]
        .replace(/<x-menu\.icon([^>]*)\/>/g, '<i$1></i>')
        .replaceAll("@js(__('games.builder.saving'))", "'Saving...'")
        .replaceAll('@js($submitLabel)', `'${label}'`)
        .replaceAll("{{ __('games.builder.saving') }}", 'Saving...')
        .replaceAll("{{ __('tickets.builder.ready_hint') }}", 'Ready to save.')
        .replaceAll("{{ __('tickets.builder.incomplete_hint') }}", 'Not complete.')
        .replaceAll('{{ $submitLabel }}', label)
        .replaceAll('{{ $cancelLabel }}', 'Cancel');
}

const question = (text, answer, ticket = 1) => ({ ticket, question: text, answer });

const BOOT = {
    title: 'Biletlar',
    description: 'Sinov uchun tayyorlangan qisqacha izoh.',
    language: 'uz',
    maxQuestionsPerTicket: 5,
    maxTickets: 60,
    maxQuestions: 100,
    selectedGrades: ['9'],
    subjectId: '7',
    subjects: [{ id: 7, name: 'Kimyo', grade_ids: [9] }],
    imageUploadUrl: '/upload',
    labels: {},
    visibility: 'private',
};

const EXTRAS = {
    minQuestions: 5,
    languageCodes: ['uz', 'ru', 'en', 'de', 'es'],
    serverErrors: {},
    labels: {
        titleRequired: 'Enter the title.',
        titleMin: 'Title too short.',
        languageRequired: 'Choose the language.',
        gradeRequired: 'Choose the grade.',
        subjectRequired: 'Choose the subject.',
        questionsMin: 'Add at least :min questions.',
        ticketIncomplete: 'Each ticket needs a full question.',
        questionRequired: 'Enter the question.',
        answerRequired: 'Enter the answer.',
    },
};

const harnessHtml = (boot, extras, editing = '') => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>tickets reveal harness</title>
<style>[x-cloak]{display:none}</style></head>
<body>
<form id="form" x-data="ticketsBuilder(window.__boot, window.__extras)" method="POST" action="/save" ${formAttributes()}>
    ${editing}
    <div data-builder-field="title"><input id="ticketsTitle" name="title" x-model="title"></div>
    <div data-builder-field="grade"><button type="button">8</button></div>
    <div data-builder-field="language" :data-invalid="isMarked('language') ? 'true' : null"><button type="button" id="language-pill" @click="language = 'uz'">uz</button><input type="hidden" name="language" :value="language"></div>
    <div data-builder-field="subject"><button type="button" id="subject_id">Fan</button></div>
    <div data-builder-field="tickets" tabindex="-1" :data-invalid="isMarked('tickets') ? 'true' : null">Biletlar</div>
    <template x-for="(entry, index) in flatQuestions" :key="entry.uid">
        <div>
            <input type="hidden" :name="'questions[' + index + '][ticket]'" :value="entry.ticket">
            <input type="hidden" :name="'questions[' + index + '][question]'" :value="entry.question">
            <input type="hidden" :name="'questions[' + index + '][answer]'" :value="entry.answer">
        </div>
    </template>
    <template x-for="(ticket, ticketIndex) in tickets" :key="ticket.uid">
        <div :data-builder-item="ticket.uid" tabindex="-1" :data-invalid="isItemMarked(ticket) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(ticket, 'ticket')) ? ticket.uid + '-ticket-error' : null">
            <p :id="ticket.uid + '-ticket-error'" x-show="submissionAttempted && ticketIssue(ticket, ticketIndex)" x-text="ticketIssue(ticket, ticketIndex)"></p>
            <template x-for="(item, questionIndex) in ticket.questions" :key="item.uid">
                <div :data-builder-item="item.uid">
                    <textarea :id="'ticketQuestion-' + item.uid" x-model="item.question"></textarea>
                    <textarea :id="'ticketAnswer-' + item.uid" x-model="item.answer" :aria-invalid="isMarked(itemErrorKey(item, 'answer')) ? 'true' : null" :aria-describedby="isMarked(itemErrorKey(item, 'answer')) ? item.uid + '-answer-error' : null"></textarea>
                    <p :id="item.uid + '-answer-error'" x-show="submissionAttempted && answerIssue(item)" x-text="answerIssue(item)"></p>
                </div>
            </template>
        </div>
    </template>
    <button id="save" type="submit" :disabled="submitting">Saqlash</button>
</form>
<script>
window.__boot = ${JSON.stringify(boot)};
window.__extras = ${JSON.stringify(extras)};
document.addEventListener('alpine:init', () => {
    window.Alpine.store('toasts', {
        items: [],
        nextId: 1,
        push(toast) { const id = this.nextId++; this.items.push({ id, visible: true, type: toast.type, message: toast.message }); return id; },
        remove(id) { this.items = this.items.map((toast) => (toast.id === id ? { ...toast, visible: false } : toast)); },
        mutate(id, callback) { this.items = this.items.map((toast) => (toast.id === id ? callback({ ...toast }) : toast)); },
    });
});
</script>
<script type="module" src="/js/tickets.js"></script>
<script type="module" src="/alpine.js"></script>
</body></html>`;

async function openHarness(page, { boot = {}, extras = {}, editing = '', coverUpload = null } = {}) {
    const posts = [];

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());

        if (pathname === '/') {
            return route.fulfill({ contentType: 'text/html', body: harnessHtml({ ...BOOT, ...boot }, { ...EXTRAS, ...extras }, editing) });
        }

        if (pathname.startsWith('/css/')) {
            return route.fulfill({ contentType: 'text/javascript', body: 'export {};' });
        }

        if (pathname.startsWith('/js/')) {
            return route.fulfill({ contentType: 'text/javascript', path: path.join(JS_ROOT, pathname.slice('/js/'.length)) });
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        if (pathname === '/cover-upload') {
            return coverUpload(route);
        }

        if (pathname === '/save') {
            posts.push(request.postData() || '');

            return route.fulfill({ contentType: 'text/html', body: '<p>saved</p>' });
        }

        return route.fulfill({ status: 404, body: '' });
    });

    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => typeof window.Alpine?.$data(document.querySelector('#form'))?.collectErrors === 'function');

    return { posts };
}

test('three complete questions are refused at the tickets header instead of posting a set the server rejects', async ({ page }) => {
    const { posts } = await openHarness(page, { boot: { questions: [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C')] } });

    await page.locator('#save').click();

    await expect(page.locator('[data-builder-field="tickets"]')).toBeFocused();
    await expect(page.locator('[data-builder-field="tickets"]')).toHaveAttribute('data-invalid', 'true');
    expect(posts).toEqual([]);
});

test('a question written without its answer blocks the save and moves focus to the empty answer', async ({ page }) => {
    const questions = [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D'), question('Besh', 'E'), question('Olti', '', 2), question('Yetti', 'G', 2)];
    const { posts } = await openHarness(page, { boot: { questions } });

    await page.locator('#save').click();

    const answer = page.locator('textarea[id^="ticketAnswer-"]').nth(5);
    await expect(answer).toBeFocused();
    await expect(answer).toHaveAttribute('aria-invalid', 'true');
    const describedBy = await answer.getAttribute('aria-describedby');
    await expect(page.locator(`[id="${describedBy}"]`)).toHaveText('Enter the answer.');
    expect(posts).toEqual([]);
});

test('an unknown replayed language code is cleared and revealed', async ({ page }) => {
    const questions = [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D'), question('Besh', 'E')];
    const { posts } = await openHarness(page, { boot: { questions, language: 'xx' } });

    await page.locator('#save').click();

    await expect(page.locator('[data-builder-field="language"]')).toHaveAttribute('data-invalid', 'true');
    await expect(page.locator('#language-pill')).toBeFocused();
    expect(posts).toEqual([]);
});

test('a complete set posts once with every question, and Enter in the title never submits', async ({ page }) => {
    const questions = [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D', 2), question('Besh', 'E', 2)];
    const { posts } = await openHarness(page, { boot: { questions } });

    await page.locator('#ticketsTitle').focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);

    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toContain('questions%5B4%5D%5Banswer%5D=E');
});

test('a server error on a posted question is revealed at that answer after the redirect back', async ({ page }) => {
    const questions = [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D'), question('Besh', 'E')];
    const { posts } = await openHarness(page, { boot: { questions }, extras: { serverErrors: { 'questions.2.answer': ['Server refused this answer.'] } } });

    await expect(page.locator('textarea[id^="ticketAnswer-"]').nth(2)).toBeFocused();

    await page.locator('#save').click();
    await page.waitForTimeout(300);
    expect(posts).toEqual([]);

    await page.locator('textarea[id^="ticketAnswer-"]').nth(2).fill('C2');
    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
});

test('a ticket with no complete question is marked and its reason is brought into view', async ({ page }) => {
    const questions = [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D'), question('Besh', 'E'), question('', '', 2)];
    const { posts } = await openHarness(page, { boot: { questions } });

    await page.locator('#save').click();

    const emptyTicket = page.locator('div[data-builder-item][tabindex="-1"]').nth(1);
    await expect(emptyTicket).toBeFocused();
    await expect(emptyTicket).toHaveAttribute('data-invalid', 'true');
    const reason = page.locator(`[id="${await emptyTicket.getAttribute('aria-describedby')}"]`);
    await expect(reason).toHaveText('Each ticket needs a full question.');
    await expect(reason).toBeInViewport();
    expect(posts).toEqual([]);
});

const five = () => [question('Bir', 'A'), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D'), question('Besh', 'E')];
const builderData = (page, body) => page.evaluate((source) => new Function('b', 'form', source)(window.Alpine.$data(document.querySelector('#form')), document.querySelector('#form')), body);

test('an answer written without its question blocks the save at the empty question', async ({ page }) => {
    const { posts } = await openHarness(page, { boot: { questions: [...five(), question('Olti', 'F', 2), question('', 'G', 2)] } });

    await page.locator('#save').click();

    await expect(page.locator('textarea[id^="ticketQuestion-"]').nth(6)).toBeFocused();
    expect(posts).toEqual([]);
});

test('a blocked click never starts the submit, and an edit made before the render tick is caught by the re-check', async ({ page }) => {
    const { posts } = await openHarness(page, { boot: { questions: five() } });

    const blocked = await builderData(page, "b.title = ''; b.prepareForSubmit({ preventDefault() {}, target: form }); return b.submitting;");
    expect(blocked).toBe(false);

    const started = await builderData(page, "b.title = 'Biletlar'; b.prepareForSubmit({ preventDefault() {}, target: form }); const value = b.submitting; b.tickets[0].questions[0].answer = ''; return value;");
    expect(started).toBe(true);
    await page.waitForTimeout(300);

    expect(posts).toEqual([]);
    expect(await builderData(page, 'return [b.submitting, b.revealedKey];')).toEqual([false, 'tickets']);
});

test('every tickets rule reports its own entry', async ({ page }) => {
    await openHarness(page, { boot: { questions: five() } });

    const results = await builderData(page, `
        const run = (mutate) => { const snapshot = JSON.stringify({ title: b.title, description: b.description, grades: b.selectedGrades, subject: b.subjectId, subjects: b.subjects, maxQuestions: b.maxQuestions, maxTickets: b.maxTickets, tickets: b.tickets }); mutate(); const keys = b.collectErrors().map((entry) => entry.key.split('.').pop()); const restored = JSON.parse(snapshot); b.title = restored.title; b.description = restored.description; b.selectedGrades = restored.grades; b.subjectId = restored.subject; b.subjects = restored.subjects; b.maxQuestions = restored.maxQuestions; b.maxTickets = restored.maxTickets; b.tickets = restored.tickets; return keys; };
        return {
            title: run(() => { b.title = 'ab'; }),
            description: run(() => { b.description = 'd'.repeat(301); }),
            grade: run(() => { b.selectedGrades = []; }),
            subject: run(() => { b.subjectId = ''; }),
            subjectGrade: run(() => { b.subjects = [{ id: 7, name: 'Kimyo', grade_ids: [5] }, { id: 8, name: 'Fizika', grade_ids: [9] }]; }),
            questionMax: run(() => { b.tickets[0].questions[0].question = 'q'.repeat(2001); }),
            answerMax: run(() => { b.tickets[0].questions[0].answer = 'a'.repeat(5001); }),
            uploading: run(() => { b.tickets[0].questions[0].uploading = true; }),
            perTicket: run(() => { b.tickets[0].questions.push(b.makeQuestion({ question: 'Olti', answer: 'F' })); }),
            maxQuestions: run(() => { b.maxQuestions = 4; }),
            maxTickets: run(() => { b.maxTickets = 0; }),
            titleMaxMessage: (() => { const before = b.title; b.title = 't'.repeat(151); const message = b.collectErrors().find((entry) => entry.key === 'title')?.message; b.title = before; return message; })(),
            subjectRequiredMessage: (() => { const before = b.subjectId; b.subjectId = ''; const message = b.collectErrors().find((entry) => entry.key === 'subject')?.message; b.subjectId = before; return message; })(),
        };
    `);

    expect(results).toEqual({
        title: ['title'],
        description: ['description'],
        grade: ['grade'],
        subject: ['subject'],
        subjectGrade: ['subject'],
        questionMax: ['question'],
        answerMax: ['answer'],
        uploading: ['image'],
        perTicket: ['ticket'],
        maxQuestions: ['tickets'],
        maxTickets: ['tickets'],
        titleMaxMessage: 'titleMax',
        subjectRequiredMessage: 'Choose the subject.',
    });
});

test('a double click posts once', async ({ page }) => {
    const { posts } = await openHarness(page, { boot: { questions: five() } });

    await page.locator('#save').dblclick();
    await expect.poll(() => posts.length).toBe(1);
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
});

test('the pageshow reset clears a submit that was in flight', async ({ page }) => {
    await openHarness(page, { boot: { questions: five() } });

    const result = await builderData(page, "b.submitting = true; window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })); return b.submitting;");

    expect(result).toBe(false);
});

test('a server error index follows the posted order, which skips empty rows', async ({ page }) => {
    const questions = [question('Bir', 'A'), question('', ''), question('Ikki', 'B'), question('Uch', 'C'), question('Tort', 'D'), question('Besh', 'E', 2)];
    await openHarness(page, { boot: { questions }, extras: { serverErrors: { 'questions.1.answer': ['Server refused this answer.'] } } });

    await expect(page.locator('textarea[id^="ticketAnswer-"]').nth(2)).toBeFocused();
});

test('a server error on a question ticket number is revealed at the tickets header', async ({ page }) => {
    await openHarness(page, { boot: { questions: five() }, extras: { serverErrors: { 'questions.0.ticket': ['Bad ticket.'] } } });

    await expect(page.locator('[data-builder-field="tickets"]')).toBeFocused();
});

test('repeated blocked clicks leave exactly one builder warning visible', async ({ page }) => {
    await openHarness(page, { boot: { questions: [question('Bir', 'A')] } });

    await page.locator('#save').click();
    await builderData(page, "b.title = '';");
    await page.locator('#save').click();

    const visible = await page.evaluate(() => window.Alpine.store('toasts').items.filter((toast) => toast.visible).map((toast) => toast.message));
    expect(visible).toEqual(['Enter the title.']);
});

test('a second submit while the first is in flight never reaches the native submit', async ({ page }) => {
    await openHarness(page, { boot: { questions: five() } });

    const submits = await page.evaluate(async () => {
        let count = 0;
        const original = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function () { count += 1; };
        const builder = window.Alpine.$data(document.querySelector('#form'));
        const form = document.querySelector('#form');
        builder.prepareForSubmit({ preventDefault() {}, target: form });
        builder.prepareForSubmit({ preventDefault() {}, target: form });
        await new Promise((resolve) => setTimeout(resolve, 200));
        HTMLFormElement.prototype.submit = original;

        return count;
    });

    expect(submits).toBe(1);
});

test('a set changed meanwhile shows its notice first and saves on the next click', async ({ page }) => {
    const editing = '<div data-builder-summary role="alert" tabindex="-1">Changed.</div>';
    const { posts } = await openHarness(page, { boot: { questions: five() }, extras: { serverErrors: { revision: ['Changed.'] } }, editing });

    await expect(page.locator('[data-builder-summary]')).toBeFocused();

    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
});

for (const [answer, status, body, uuid] of [['taken', 200, '{"data":{"media_uuid":"new-cover"}}', 'new-cover'], ['refused', 500, '{}', '']]) {
    test(`a cover chosen on the edit page is sent ahead, and the save waits for it (${answer})`, async ({ page }) => {
        const editing = '<input type="file" name="cover_image" x-ref="coverInput" @change="onCoverChange($event)"><input type="hidden" name="cover_media_uuid" :value="removeCover ? \'\' : coverMediaUuid">';
        const { posts } = await openHarness(page, {
            boot: { questions: five(), coverUploadUrl: '/cover-upload', coverMediaUuid: 'stored-cover' },
            editing,
            coverUpload: async (route) => {
                await new Promise((resolve) => setTimeout(resolve, 600));
                await route.fulfill({ status, contentType: 'application/json', body });
            },
        });

        await page.locator('[name="cover_image"]').setInputFiles({ name: 'muqova.png', mimeType: 'image/png', buffer: Buffer.from('png') });
        await page.locator('#save').dblclick({ force: true });

        await expect.poll(() => posts.length, { timeout: 5000 }).toBe(1);
        const sent = new URLSearchParams(posts[0]);
        expect([sent.get('cover_media_uuid'), sent.get('cover_image')]).toEqual([uuid, uuid === '' ? 'muqova.png' : '']);
        await page.waitForTimeout(200);
        expect(posts.length).toBe(1);
    });
}

test('a cover whose upload answers after the next one does not take its place', async ({ page }) => {
    const uploads = [];
    const editing = '<input type="file" name="cover_image" x-ref="coverInput" @change="onCoverChange($event)"><input type="hidden" name="cover_media_uuid" :value="removeCover ? \'\' : coverMediaUuid">';
    const { posts } = await openHarness(page, {
        boot: { questions: five(), coverUploadUrl: '/cover-upload' },
        editing,
        coverUpload: (route) => uploads.push((uuid) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { media_uuid: uuid } }) })),
    });
    const choose = (name) => page.locator('[name="cover_image"]').setInputFiles({ name, mimeType: 'image/png', buffer: Buffer.from(name) });
    const held = () => page.evaluate(() => window.Alpine.$data(document.querySelector('#form')).coverMediaUuid);

    await choose('birinchi.png');
    await expect.poll(() => uploads.length).toBe(1);
    await choose('ikkinchi.png');
    await expect.poll(() => uploads.length).toBe(2);
    await uploads[1]('second-cover');
    await expect.poll(held).toBe('second-cover');
    const answered = page.waitForResponse('**/cover-upload');
    await uploads[0]('first-cover');
    await answered;
    await page.waitForTimeout(200);

    expect(await held()).toBe('second-cover');
    await page.locator('#save').click();
    await expect.poll(() => posts.length).toBe(1);
    expect(new URLSearchParams(posts[0]).get('cover_media_uuid')).toBe('second-cover');
});

test('the footer says it is saving while the save waits for the cover', async ({ page }) => {
    let answer;
    const answered = new Promise((resolve) => { answer = resolve; });
    const editing = `<input type="file" name="cover_image" x-ref="coverInput" @change="onCoverChange($event)"><div id="footer">${footerMarkup('Update tickets')}</div>`;
    const { posts } = await openHarness(page, {
        boot: { questions: five(), coverUploadUrl: '/cover-upload' },
        editing,
        coverUpload: async (route) => {
            await answered;
            await route.fulfill({ status: 200, contentType: 'application/json', body: '{"data":{"media_uuid":"new-cover"}}' });
        },
    });
    const footer = page.locator('#footer');
    const button = footer.locator('button[type="submit"]');

    await expect(footer.locator('p')).toHaveText('Ready to save.', { useInnerText: true });
    await expect(button).toHaveText('Update tickets');
    await expect(button).toHaveAttribute('aria-busy', 'false');
    await expect(button.locator('.animate-spin')).toHaveCSS('display', 'none');

    await page.locator('[name="cover_image"]').setInputFiles({ name: 'muqova.png', mimeType: 'image/png', buffer: Buffer.from('png') });
    await button.click();

    await expect(button).toHaveText('Saving...');
    await expect(button).toBeDisabled();
    await expect(button).toHaveAttribute('aria-busy', 'true');
    await expect(button.locator('.animate-spin')).not.toHaveCSS('display', 'none');
    await expect(footer.locator('p')).toHaveText('Saving...', { useInnerText: true });
    expect(posts).toEqual([]);

    answer();
    await expect.poll(() => posts.length).toBe(1);
});

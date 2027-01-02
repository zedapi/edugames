import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const JS_ROOT = path.resolve(HERE, '../../resources/js');
const ALPINE_SCRIPT = path.resolve(HERE, '../../node_modules/alpinejs/dist/cdn.js');
const ORIGIN = 'https://builder-back-harness.test';
const read = (file) => readFileSync(path.resolve(HERE, '../../resources', file), 'utf8');
const gameView = (name) => read(`views/pages/games/${name}.blade.php`);

const cut = (source, pattern, what) => {
    const match = source.match(pattern);

    if (!match) {
        throw new Error(`${what} not found`);
    }

    return match[0];
};

const formTag = (form) => cut(gameView(`partials/${form}-form`), /<form\b(?:"[^"]*"|[^">])*method="POST"(?:"[^"]*"|[^">])*>/, `form tag of ${form}`);

const editFormTag = (form) => (/@(?:isset\(\$editing\)|if \(\$isEdit\))\s*autocomplete="off"\s*@end(?:isset|if)/.test(formTag(form))
    ? '<form method="POST" action="/save" autocomplete="off">'
    : '<form method="POST" action="/save">');

const pageHtml = (tag, { plain, title, revision }) => `<!doctype html>
<html lang="uz"><head><meta charset="utf-8"><title>edit</title></head>
<body>
<div ${plain ? '' : `x-data="{ title: '${title}', revision: '${revision}' }"`}>
    ${tag}
        <input type="hidden" name="revision" value="${revision}" autocomplete="off" ${plain ? '' : ':value="revision"'}>
        <input type="text" name="title" value="${title}" ${plain ? '' : 'x-model="title"'}>
    </form>
</div>
<script type="module" src="/alpine.js"></script>
</body></html>`;

async function postedAfterBack(page, tag, plain) {
    let served = { plain, title: 'Opened title', revision: 'opened' };

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const { pathname } = new URL(route.request().url());

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        return route.fulfill({
            contentType: 'text/html',
            headers: { 'Cache-Control': 'no-store, private' },
            body: pathname === '/edit' ? pageHtml(tag, served) : '<p>elsewhere</p>',
        });
    });

    await page.goto(`${ORIGIN}/edit`);
    await page.waitForFunction(() => Boolean(window.Alpine));
    await page.locator('[name="title"]').fill('Typed in the old tab');
    await page.goto(`${ORIGIN}/elsewhere`);
    served = { plain, title: 'Stored elsewhere', revision: 'stored' };
    await page.goBack();
    await page.waitForFunction(() => Boolean(window.Alpine));
    await page.waitForTimeout(300);

    return page.evaluate(() => Object.fromEntries(new FormData(document.querySelector('form'))));
}

for (const form of ['content-set', 'match-pairs', 'grouping', 'jeopardy']) {
    test(`the browser lays nothing old over the ${form} editor, whose draft brings the typed text back`, async ({ page }) => {
        expect(await postedAfterBack(page, editFormTag(form), form === 'jeopardy')).toEqual({ revision: 'stored', title: 'Stored elsewhere' });
    });
}

test('without the attribute the browser lays the old text over the fresh version', async ({ page }) => {
    expect(await postedAfterBack(page, '<form method="POST" action="/save">', true)).toEqual({ revision: 'stored', title: 'Typed in the old tab' });
});

const APP_SOURCE = read('js/app.js');
const QUIZ_SOURCE = APP_SOURCE.slice(APP_SOURCE.indexOf('const normalizeBuilderType = (type) =>'), APP_SOURCE.indexOf('\nconst startAlpine = () =>'));
const CONDITION = /@(?:if|isset)\s*\(((?:[^()]|\((?:[^()]|\([^()]*\))*\))*)\)([\s\S]*?)@end(?:if|isset)/g;

const rendered = (markup, values, returned) => {
    const left = [...values];

    return markup
        .replace(CONDITION, (_, condition, body) => {
            const wanted = /old\(\)|returned/.test(condition) ? returned !== undefined : !condition.includes('$bound');

            return wanted ? body : '';
        })
        .replace(/\{\{[^}]*\}\}/g, () => left.shift() ?? '');
};

const hiddenRevision = (source, { revision, returned }) => rendered(cut(source, /<input type="hidden" name="revision"[^\n]*autocomplete="off">/, 'hidden revision'), [revision, returned], returned);
const TICKETS_FORM = gameView('partials/tickets-form');
const QUIZ_FORM = gameView('partials/online-quiz-subject-form');
const SPEED_FORM = gameView('speed-reading-form');
const subjects = [{ id: 7, name: 'Kimyo', grade_ids: [9] }];
const html = (value) => JSON.stringify(value).replaceAll('<', '\\u003c');

const FORMS = {
    tickets: {
        pictures: {
            choose: (b) => {
                const second = b.tickets[0].questions[1];
                Object.assign(second, { tempMediaUuid: 'new-picture', imageUrl: '/new-picture' });
                Object.assign(b, { coverMediaUuid: 'new-cover', coverServedPreview: '/new-cover', coverPreview: 'blob:gone' });
            },
            held: (b) => [...b.tickets[0].questions.slice(0, 2).map((row) => [row.existingMediaUuid, row.tempMediaUuid, row.imageUrl]), [b.coverMediaUuid, b.coverPreview]],
        },
        title: '[name="title"]',
        text: '[data-question]',
        scripts: '<script type="module" src="/js/tickets.js"></script>',
        body: (state) => `
            ${rendered(cut(TICKETS_FORM, /<form\b(?:"[^"]*"|[^">])*>/, 'tickets form'), ['/save']).replace(/x-data="[^"]*"/, 'x-data="ticketsBuilder(window.__boot, window.__extras)"')}
                ${hiddenRevision(gameView('partials/edit-guard'), state)}
                <input name="title" x-model="title">
                <input type="hidden" name="visibility" :value="visibility">
                <template x-for="(entry, index) in flatQuestions" :key="entry.uid">
                    <div>
                        <input type="hidden" name="text" :value="entry.question" :disabled="index > 0">
                        <textarea data-question x-model="tickets.flatMap((ticket) => ticket.questions)[index].question"></textarea>
                    </div>
                </template>
                <button id="public" type="button" @click="visibility = 'public'">public</button>
                <button id="save" type="submit">save</button>
            </form>
            <script>
                window.__boot = ${html({ title: state.title, description: 'Sinov uchun tayyorlangan qisqacha izoh.', language: 'uz', visibility: state.visibility, maxQuestionsPerTicket: 5, maxTickets: 60, maxQuestions: 100, selectedGrades: ['9'], subjectId: '7', subjects, labels: {}, questions: [state.text, 'Ikki', 'Uch', 'To‘rt', 'Besh'].map((question, index) => ({ persistedId: String(index + 1), ticket: 1, question, answer: 'A', existing_media_uuid: index === 0 ? state.picture : '', existingImagePreviewUrl: index === 0 ? `/${state.picture}` : '' })) })};
                window.__extras = { minQuestions: 5, languageCodes: ['uz'], serverErrors: {}, labels: {} };
            </script>`,
    },
    'online quiz': {
        pictures: {
            choose: (b) => {
                Object.assign(b.questions[1], { temp_image_id: 'new-picture', imageServerPreviewUrl: '/new-picture', imagePreviewUrl: 'blob:gone' });
                Object.assign(b, { coverMediaId: 'new-cover', coverIsTemporary: true, coverPreviewUrl: '/new-cover' });
            },
            held: (b) => [...b.questions.slice(0, 2).map((row) => [row.existing_media_id, row.temp_image_id, row.imagePreviewUrl]), [b.coverMediaId, b.coverPreviewUrl]],
        },
        title: '[name="name"]',
        text: '[data-question]',
        scripts: `<script type="module">
            import * as reveal from '/js/lib/builder-error-reveal.js';
            import * as typedPage from '/js/lib/typed-page.js';
            Object.assign(window, reveal, { typedPage });
            window.readMigrated = () => null;
            window.revokeObjectUrl = () => {};
            window.resolveCachedImagePreviewUrl = async (url) => url;
            window.mediaReference = (uuid, legacy = '') => String(uuid ?? '').trim() || String(legacy ?? '').trim();
            window.mediaFieldName = (base) => base + '_uuid';
        </script><script type="module" src="/quiz.js"></script>`,
        body: (state) => `
            <div x-data="onlineQuizSubjectForm(window.__config)">
                ${rendered(cut(QUIZ_FORM, /<form method="POST" action="\{\{ \$action \}\}"[^\n]*>/, 'quiz form'), ['/save'])}
                    ${hiddenRevision(QUIZ_FORM, state)}
                    <input name="name" x-model="form.name">
                    <input type="hidden" name="visibility" :value="form.visibility">
                    <template x-for="(question, index) in questions" :key="question.uid">
                        <textarea data-question :name="index === 0 ? 'text' : null" x-model="question.question_text"></textarea>
                    </template>
                    <button id="public" type="button" @click="form.visibility = 'public'">public</button>
                    <button id="save" type="submit">save</button>
                </form>
            </div>
            <script>
                window.__config = ${html({ subjects, minQuestions: 2, maxQuestions: 100, validationErrors: {}, serverErrors: {}, labels: {}, initial: { name: state.title, description: 'Sinov uchun tayyorlangan qisqacha izoh.', language: 'uz', grade_ids: ['9'], subject_id: '7', visibility: state.visibility, questions: [state.text, 'Ikki'].map((text, index) => ({ question_id: index + 1, existing_media_id: index === 0 ? state.picture : '', existingImagePreviewUrl: index === 0 ? `/${state.picture}` : '', question_text: text, option_a: 'A', option_b: 'B', correct_option: 0, time_limit_sec: 20, points: 1000 })) } })};
            </script>`,
    },
    'speed reading': {
        title: '[name="title"]',
        text: '[name="body"]',
        scripts: `<script type="module">
            import * as builderErrorReveal from '/js/lib/builder-error-reveal.js';
            import * as typedPage from '/js/lib/typed-page.js';
            Object.assign(window, { builderErrorReveal, typedPage });
        </script><script type="module" src="/js/speed-reading-form.js"></script>`,
        body: (state) => `
            <div x-data="speedReadingForm({ titleLength: 0, bodyText: '', visibility: '${state.visibility}', language: 'uz', messages: {} })">
                ${rendered(cut(SPEED_FORM, /<form method="POST" action="\{\{ \$action \}\}"[^\n]*>/, 'speed reading form'), ['/save'])}
                    ${hiddenRevision(SPEED_FORM, state)}
                    <input name="title" value="${state.title}" x-ref="title">
                    <textarea name="body" x-ref="body">${state.text}</textarea>
                    <input type="hidden" name="visibility" x-model="visibility">
                    <button id="public" type="button" @click="visibility = 'public'">public</button>
                    <button id="save" type="submit">save</button>
                </form>
            </div>`,
    },
};

const posted = (request) => {
    const body = request.postData() || '';
    const field = (name) => (body.includes('Content-Disposition')
        ? body.match(new RegExp(`name="${name}"\\r\\n\\r\\n([\\s\\S]*?)\\r\\n--`))?.[1]
        : new URLSearchParams(body).get(name)) ?? undefined;

    return { title: field('title') ?? field('name'), text: field('text') ?? field('body'), visibility: field('visibility'), revision: field('revision') };
};

async function openEditor(page, kind) {
    const form = FORMS[kind];
    const site = { stored: { title: 'Saqlangan nom', text: 'Saqlangan matn', visibility: 'private', picture: 'picture-1', revision: 'opened' }, refused: null, posts: [], cutOff: false };

    await page.context().route(`${ORIGIN}/**`, async (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());
        const answer = (body) => route.fulfill({ contentType: 'text/html', headers: { 'Cache-Control': 'no-store, private' }, body: `<!doctype html><meta charset="utf-8">${body}` });

        if (pathname === '/edit') {
            const refused = site.refused;
            site.refused = null;

            return answer(`${refused ? '<p data-notice>changed</p>' : ''}${form.body({ ...site.stored, ...refused })}${form.scripts}<script type="module" src="/alpine.js"></script>`);
        }

        if (pathname === '/save') {
            if (site.cutOff) {
                return route.abort('internetdisconnected');
            }

            const sent = posted(request);
            site.posts.push(sent);

            if (sent.revision !== site.stored.revision) {
                site.refused = { ...sent, revision: site.stored.revision, returned: sent.revision };

                return answer('<script>location.replace("/edit")</script>');
            }

            site.stored = { ...site.stored, ...sent, revision: `saved-${site.posts.length}` };

            return answer('<p data-saved>saved</p>');
        }

        if (pathname === '/alpine.js') {
            return route.fulfill({ contentType: 'text/javascript', path: ALPINE_SCRIPT });
        }

        if (pathname === '/quiz.js') {
            return route.fulfill({ contentType: 'text/javascript', body: QUIZ_SOURCE });
        }

        if (pathname.startsWith('/js/')) {
            return route.fulfill({ contentType: 'text/javascript', path: path.join(JS_ROOT, pathname.slice('/js/'.length)) });
        }

        return pathname.startsWith('/css/') ? route.fulfill({ contentType: 'text/javascript', body: 'export {};' }) : answer('<p>elsewhere</p>');
    });

    const ready = async () => {
        await expect(page.locator(form.title)).not.toHaveValue('');
        await page.waitForFunction(() => Boolean(window.history.state?.typedPage));
    };
    const shown = async () => ({
        title: await page.locator(form.title).inputValue(),
        text: await page.locator(form.text).first().inputValue(),
        visibility: await page.locator('[name="visibility"]').inputValue(),
        revision: await page.locator('[name="revision"]').inputValue(),
    });

    await page.goto(`${ORIGIN}/edit`);
    await ready();

    return {
        site,
        ready,
        shown,
        title: page.locator(form.title),
        save: () => page.locator('#save').click(),
        async type() {
            await page.locator(form.title).fill('Yozilgan nom');
            await page.locator(form.text).first().fill('Yozilgan uzun matn');
            await page.locator('#public').click();
        },
        async leaveAndBack(change = {}) {
            await page.evaluate(() => { window.__sameDocument = true; });
            await page.goto(`${ORIGIN}/elsewhere`);
            Object.assign(site.stored, change);
            await page.goBack();
            await ready();
            expect(await page.evaluate(() => window.__sameDocument)).toBeUndefined();
        },
    };
}

const TYPED = { title: 'Yozilgan nom', text: 'Yozilgan uzun matn', visibility: 'public' };
const MOVED = { title: 'Boshqa oynada saqlangan', revision: 'moved' };

for (const kind of Object.keys(FORMS)) {
    test(`${kind}: Back, a reload and a save cut off by the network give the typed text again`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.type();
        await editor.leaveAndBack();
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });

        await Promise.all([page.waitForEvent('load'), page.evaluate(() => window.location.reload())]);
        await editor.ready();
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });

        editor.site.cutOff = true;
        const failed = page.waitForEvent('requestfailed', (request) => request.url().endsWith('/save'));
        await editor.save();
        await failed;
        await page.waitForTimeout(300);
        editor.site.cutOff = false;
        if (await page.locator('#save').count() === 0) {
            await page.goBack();
        }
        await editor.ready();
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });
    });

    test(`${kind}: text that comes back from an older opening goes with the version it was opened with`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.type();
        await editor.leaveAndBack(MOVED);
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });

        await editor.save();
        await expect(page.locator('[data-notice]')).toBeVisible();
        await editor.ready();
        expect(editor.site.posts).toEqual([{ ...TYPED, revision: 'opened' }]);
        expect(editor.site.stored).toMatchObject(MOVED);
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'moved' });

        await editor.leaveAndBack();
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });
    });

    test(`${kind}: after a completed save, Back and a small change save without the notice`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.type();
        await editor.save();
        await expect(page.locator('[data-saved]')).toBeVisible();
        await page.goBack();
        await editor.ready();
        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'saved-1' });

        await editor.title.fill('Kichik tuzatish');
        await editor.save();
        await expect(page.locator('[data-saved]')).toBeVisible();
        expect(editor.site.stored).toMatchObject({ ...TYPED, title: 'Kichik tuzatish', revision: 'saved-2' });
    });

    test(`${kind}: with nothing typed Back shows the stored version`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.leaveAndBack(MOVED);

        expect(await editor.shown()).toEqual({ ...MOVED, text: 'Saqlangan matn', visibility: 'private' });
    });
}

const onBuilder = (page, kind, run, settings = {}) => page.locator(FORMS[kind].title).evaluate((element, [body, given]) => new Function('b', 'given', `return (${body})(b, given)`)(window.Alpine.$data(element), given), [run.toString(), settings]);

for (const kind of ['tickets', 'online quiz']) {
    const { choose, held } = FORMS[kind].pictures;

    test(`${kind}: a picture and a cover uploaded before Back stay with the typed text, a stored picture is the one of today`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.type();
        await onBuilder(page, kind, choose);
        await editor.leaveAndBack({ ...MOVED, picture: 'picture-2' });

        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });
        expect(await onBuilder(page, kind, held)).toEqual([['picture-2', '', '/picture-2'], ['', 'new-picture', '/new-picture'], ['new-cover', '/new-cover']]);
    });

    test(`${kind}: uploads older than the server keeps them are left out of the typed text`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.type();
        await onBuilder(page, kind, choose);
        await page.goto(`${ORIGIN}/elsewhere`);
        await page.evaluate(() => Object.keys(sessionStorage).filter((key) => key.startsWith('edugames:typed:')).forEach((key) => {
            const kept = JSON.parse(sessionStorage.getItem(key));
            sessionStorage.setItem(key, JSON.stringify({ ...kept, at: kept.at - 25 * 60 * 60 * 1000 }));
        }));
        await page.goBack();
        await editor.ready();

        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'opened' });
        expect(await onBuilder(page, kind, held)).toEqual([['picture-1', '', '/picture-1'], ['', '', ''], ['', '']]);
    });
}

for (const kind of Object.keys(FORMS)) {
    test(`${kind}: a page the browser kept whole is loaded anew after its own save`, async ({ page }) => {
        const editor = await openEditor(page, kind);
        await editor.type();
        editor.site.stored = { ...editor.site.stored, ...TYPED, revision: 'saved-1' };
        await onBuilder(page, kind, (b) => { b.submitting = true; });
        const loaded = page.waitForEvent('load');
        await page.evaluate(() => {
            window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }));
            window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
        });
        await loaded;
        await editor.ready();

        expect(await editor.shown()).toEqual({ ...TYPED, revision: 'saved-1' });
    });
}

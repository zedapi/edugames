import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

/**
 * The payload carrying the unavailable flag is not the same thing as the screen reading it: two
 * rounds of this task shipped a flag no renderer could see, and the only coverage was the PHP
 * payload. These run the committed renderers against a stubbed document.
 */

const read = (relative) => readFileSync(new URL(`../../${relative}`, import.meta.url), 'utf8');

function fakeDocument() {
    const make = (tag) => {
        const node = {
            tagName: String(tag).toUpperCase(),
            className: '',
            textContent: '',
            innerHTML: '',
            hidden: false,
            children: [],
            attributes: {},
            style: {
                values: {},
                setProperty(name, value) { this.values[name] = value; },
                removeProperty(name) { delete this.values[name]; },
            },
            setAttribute(name, value) { node.attributes[name] = String(value); },
            getAttribute(name) { return node.attributes[name] ?? null; },
            removeAttribute(name) { delete node.attributes[name]; },
            appendChild(child) { node.children.push(child); return child; },
            append(...nodes) { node.children.push(...nodes); },
            addEventListener() {},
            classList: {
                set: new Set(),
                add(...names) { names.forEach((name) => this.set.add(name)); },
                remove(...names) { names.forEach((name) => this.set.delete(name)); },
                toggle(name, force) { force ? this.set.add(name) : this.set.delete(name); },
                contains(name) { return this.set.has(name); },
            },
        };

        return node;
    };

    return { createElement: make, make };
}

describe('the board question modal', () => {
    const source = read('resources/jeopardy/script.js');
    const slice = source.slice(
        source.indexOf('  function fillModal(question) {'),
        source.indexOf('  function setTimerExpired(expired) {'),
    );

    const render = (question) => {
        const document = fakeDocument();
        const refs = { modalQuestionContent: document.make('div') };
        const rendered = [];
        const context = {
            document,
            refs,
            setTimerExpired: () => {},
            text: (key, fallback) => fallback,
            getQuestionFontSize: () => 24,
            getCaptionFontSize: () => 16,
            getAnswerFontSize: () => 20,
            renderTextWithMath: (target, value) => rendered.push(String(value)),
        };

        vm.runInNewContext(slice, context);
        context.fillModal(question);

        return { refs, rendered };
    };

    it('says the picture is unavailable instead of reading as a question with no content', () => {
        const { refs, rendered } = render({
            category: 'Tarix',
            points: 100,
            type: 'image',
            content: '',
            imageUrl: '',
            imageUnavailable: true,
            caption: '',
            answer: 'Javob',
        });

        assert.equal(refs.modalQuestionContent.children.length, 1, 'the note is the only thing in the modal body');

        const [note] = refs.modalQuestionContent.children;

        assert.equal(note.tagName, 'P');
        assert.equal(note.className, 'zk-question-image-unavailable');
        assert.equal(note.getAttribute('role'), 'status');
        assert.equal(note.textContent, 'The image is unavailable.');
        assert.ok(! rendered.includes('Question is missing.'), 'a question with a picture is not a missing question');
    });

    it('shows the picture when one is served', () => {
        const { refs } = render({
            category: 'Tarix',
            points: 100,
            type: 'image',
            content: '',
            imageUrl: 'https://cdn.test/f/x.webp',
            imageUnavailable: false,
            caption: '',
            answer: 'Javob',
        });

        assert.equal(refs.modalQuestionContent.children.length, 1);

        const [image] = refs.modalQuestionContent.children;

        assert.equal(image.tagName, 'IMG');
        assert.equal(image.src, 'https://cdn.test/f/x.webp');
    });

    it('still reads as missing when there is neither a picture nor a flag', () => {
        const { refs, rendered } = render({
            category: 'Tarix',
            points: 100,
            type: 'image',
            content: '',
            imageUrl: '',
            imageUnavailable: false,
            caption: '',
            answer: 'Javob',
        });

        assert.deepEqual(refs.modalQuestionContent.children, []);
        assert.ok(rendered.includes('Question is missing.'));
    });
});

describe('what the board carries from its payload to its renderer', () => {
    const source = read('resources/jeopardy/script.js');
    const slice = source.slice(
        source.indexOf('  function normalizeQuestions(list) {'),
        source.indexOf('\n\n', source.indexOf('  function normalizeQuestions(list) {')),
    );

    const normalize = (list) => {
        const context = {
            normalizePoints: (points) => Number(points || 100),
            normalizeCategory: (value) => String(value || '').trim(),
        };

        vm.runInNewContext(slice, context);

        return context.normalizeQuestions(list);
    };

    it('keeps the flag the payload set', () => {
        const [question] = normalize([{ id: 1, category: 'Tarix', points: 100, type: 'image', imageUnavailable: true }]);

        assert.equal(question.imageUnavailable, true);
        assert.equal(question.imageUrl, '');
    });

    it('leaves it false for a question the payload says nothing about', () => {
        const [question] = normalize([{ id: 1, category: 'Tarix', points: 100, type: 'text' }]);

        assert.equal(question.imageUnavailable, false);
    });
});

describe('the online quiz question media', () => {
    const source = read('resources/online-quiz/script.js');
    const slice = source.slice(
        source.indexOf('  function syncQuestionMedia(question, shouldHide) {'),
        source.indexOf('  function openQuestionMediaModal() {'),
    );

    const sync = (question, shouldHide = false) => {
        const document = fakeDocument();
        // As the committed markup ships it: the note is already hidden, so a renderer that never
        // touches it leaves it hidden and the positive case cannot pass by default.
        const note = document.make('p');
        note.className = 'oq-question-media-unavailable hidden';
        note.classList.add('oq-question-media-unavailable', 'hidden');
        const el = {
            questionMediaUnavailable: note,
            questionMediaWrap: document.make('div'),
            questionMedia: document.make('img'),
        };
        const context = {
            document,
            el,
            state: { role: 'host', currentStatus: 'question' },
            tr: (key) => key,
            closeMediaModal: () => {},
        };

        vm.runInNewContext(slice, context);
        context.syncQuestionMedia(question, shouldHide);

        return el;
    };

    it('un-hides the note for a question whose picture cannot be served', () => {
        assert.equal(sync({ imageUnavailable: true }).questionMediaUnavailable.classList.contains('hidden'), false);
    });

    it('keeps it hidden for a question whose picture is served', () => {
        assert.equal(
            sync({ imageUnavailable: false, imageUrl: 'https://cdn.test/f/x.webp' }).questionMediaUnavailable.classList.contains('hidden'),
            true,
        );
    });

    it('keeps it hidden while the room is told to hide the media altogether', () => {
        assert.equal(sync({ imageUnavailable: true }, true).questionMediaUnavailable.classList.contains('hidden'), true);
    });
});

describe('the match pairs card', () => {
    const source = read('resources/js/match-pairs.js');
    const slice = source
        .slice(source.indexOf('    renderCard(card, index) {'), source.indexOf('    handleCardClick(card) {'))
        .replace('    renderCard(card, index) {', 'function renderCard(card, index) {');

    const render = (card) => {
        const document = fakeDocument();
        const game = {
            config: {},
            format: (key, fallback, replacements = {}) => Object.entries(replacements)
                .reduce((text, [name, value]) => text.replace(`:${name}`, String(value)), fallback),
            label: (key, fallback) => fallback,
        };
        const context = {
            document,
            defaultI18n: { card_hidden: 'Card :number', card_image: 'Image :number' },
            CARD_RISE_STAGGER_CAP: 12,
        };

        vm.runInNewContext(slice, context);
        const button = context.renderCard.call(game, card, 0);

        return { button, card };
    };

    const texts = (node) => [
        node.textContent,
        ...node.children.flatMap((child) => texts(child)),
    ].filter((value) => value !== '');

    it('says the picture is unavailable on the card and in its accessible name', () => {
        const { button, card } = render({ type: 'image', unavailable: true, name: 'blocked.webp', caption: '' });

        assert.ok(texts(button).includes('Image unavailable'), 'the card reads the note');
        assert.equal(card.revealedName, 'Image unavailable', 'and announces the same thing');
        assert.ok(! texts(button).includes('blocked.webp'), 'never the refused file name');
    });

    it('shows the picture and its own name when one is served', () => {
        const { card } = render({ type: 'image', unavailable: false, name: 'photo.webp', caption: '', value: '/uz/images/x' });

        assert.equal(card.revealedName, 'photo.webp');
    });
});

/**
 * The remaining four renderers build their DOM inside long methods bound to a live page, so each
 * case wraps the committed decision block — read from the file, never retyped — in the smallest
 * signature that drives it. Reverting the block in the shipped file reddens the case.
 */
const block = (relative, from, to) => {
    const source = read(relative);
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);

    assert.ok(start !== -1 && end > start, `${relative}: ${from.trim().slice(0, 40)} not found`);

    return source.slice(start, end);
};

describe('the grouping card', () => {
    // The slice starts above the branch so the branch itself can be reverted without moving the
    // anchor the harness locates it by.
    const slice = `function renderUnavailableCard(card, element) {\n${block(
        'resources/js/grouping-game.js',
        "            card.setAttribute('aria-pressed', 'false');",
        "            } else if (element.type === 'image' && element.image_url) {",
    )}            }\n}`;

    const render = (element) => {
        const document = fakeDocument();
        const card = document.make('div');
        card.dataset = {};
        const context = { document, labels: { image_unavailable: 'Rasm mavjud emas' } };

        vm.runInNewContext(slice, context);
        context.renderUnavailableCard.call({ labels: context.labels }, card, element);

        return card;
    };

    it('reads the caption and the note on their own lines', () => {
        const card = render({ type: 'image', image_unavailable: true, text: 'Olma' });

        assert.equal(card.children.length, 1, 'the card reads the note instead of nothing');

        const [wrapper] = card.children;

        assert.equal(wrapper.className, 'gg-card__unavailable');
        assert.deepEqual(wrapper.children.map((child) => child.textContent), ['Olma', 'Rasm mavjud emas']);
        assert.deepEqual(wrapper.children.map((child) => child.className), ['gg-card__unavailable-caption', 'gg-card__image-unavailable']);
    });

    it('reads the note alone when the element has no caption', () => {
        const card = render({ type: 'image', image_unavailable: true, text: '' });

        assert.equal(card.children.length, 1);
        assert.deepEqual(card.children[0].children.map((child) => child.textContent), ['Rasm mavjud emas']);
    });

    it('builds no note for an element whose picture is served', () => {
        assert.deepEqual(render({ type: 'image', image_unavailable: false, image_url: '/uz/images/x' }).children, []);
    });
});

describe('the true or false card', () => {
    const slice = `function renderUnavailableQuestion(content, question) {\n${block(
        'resources/true-false/script.js',
        '                    if (question.type === "text") {',
        '                    } else {\n                        content.classList.add("question-content--image")',
    )}                    }\n}`;
    const helpers = `const helpers = {\n${block(
        'resources/true-false/script.js',
        '            unavailableNote() {',
        '            appendCaption(content, text) {',
    )},\n${block(
        'resources/true-false/script.js',
        '            appendCaption(content, text) {',
        '            renderCards() {',
    )}};\nhelpers`;

    const render = (question) => {
        const document = fakeDocument();
        const content = document.make('div');
        const rich = [];
        const context = {
            document,
            window: { QuizMathJax: { renderRichText: (node, text) => { rich.push(text); node.textContent = text; } } },
        };

        vm.runInNewContext(slice, context);
        const game = Object.assign(vm.runInNewContext(helpers, context), { labels: { imageUnavailable: 'Rasm mavjud emas' } });
        context.renderUnavailableQuestion.call(game, content, question);
        content.rich = rich;

        return content;
    };

    it('says the picture is unavailable and keeps the caption', () => {
        const content = render({ image_unavailable: true, caption: 'Izoh' });

        assert.deepEqual(content.children.map((child) => child.textContent), ['Rasm mavjud emas', 'Izoh']);
        assert.deepEqual(content.rich, ['Izoh']);
        assert.equal(content.children[0].getAttribute('role'), 'status');
    });

    it('builds no note for a question whose picture is served', () => {
        assert.deepEqual(render({ image_unavailable: false }).children, []);
    });
});

describe('the tug of war problem', () => {
    const slice = `function syncProblemUnavailable(unavailableEl, quiz) {\n${block(
        'resources/tug-of-war/script.js',
        '    if (unavailableEl) {',
        '\n    this.renderTextWithMath(problemTextEl',
    )}\n}`;

    const sync = (quiz) => {
        const document = fakeDocument();
        // As `tug-of-war.blade.php` ships it: hidden, so a renderer that never touches it leaves it
        // hidden and the positive case cannot pass by default.
        const note = document.make('p');
        note.hidden = true;
        const context = { document };

        vm.runInNewContext(slice, context);
        context.syncProblemUnavailable(note, quiz);

        return note;
    };

    it('shows the note for a problem whose picture cannot be served', () => {
        assert.equal(sync({ imageUnavailable: true, imageUrl: '' }).hidden, false);
    });

    it('hides it once a picture is served', () => {
        assert.equal(sync({ imageUnavailable: true, imageUrl: 'https://cdn.test/f/x.webp' }).hidden, true);
        assert.equal(sync({ imageUnavailable: false, imageUrl: '' }).hidden, true);
    });
});

describe('the online tug room question', () => {
    const slice = `function syncRoomUnavailable(els, state) {\n${block(
        'resources/game-online/script.js',
        '    if (els.questionImageUnavailable) {\n      els.questionImageUnavailable.classList.toggle(',
        '\n    if (els.questionText)',
    )}\n}`;

    const sync = (currentQuestion) => {
        const document = fakeDocument();
        const note = document.make('p');
        note.classList.add('hidden');
        const context = { document };

        vm.runInNewContext(slice, context);
        context.syncRoomUnavailable({ questionImageUnavailable: note }, { currentQuestion });

        return note;
    };

    it('un-hides the note for a question whose picture cannot be served', () => {
        assert.equal(sync({ imageUnavailable: true }).classList.contains('hidden'), false);
    });

    it('keeps it hidden for a question whose picture is served', () => {
        assert.equal(sync({ imageUnavailable: false }).classList.contains('hidden'), true);
    });
});

describe('the online tug relay', () => {
    const slice = block(
        'realtime/online-game-server.cjs',
        'function buildQuestionPayload(question, seq) {',
        '\nfunction allQuestionsExhausted(room) {',
    );

    const build = (question) => {
        const context = { Math, shuffleInPlace: () => {} };

        vm.runInNewContext(slice, context);

        return context.buildQuestionPayload({ options: ['1', '2', '3', '4'], correct: '1', ...question }, 1);
    };

    it('carries the flag the question row set', () => {
        assert.equal(build({ imageUnavailable: true }).imageUnavailable, true);
    });

    it('carries false for a question whose picture is served', () => {
        assert.equal(build({ imageUnavailable: false, imageUrl: 'https://cdn.test/f/x.webp' }).imageUnavailable, false);
    });
});

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';
import { isPlayableQuizQuestion, playableQuizQuestionCount } from '../../resources/js/lib/online-quiz-playable.js';
import { choosePlural } from '../../resources/js/lib/plural-choice.js';

const appSource = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const start = appSource.indexOf('window.onlineQuizSubjectForm = ');
const factorySource = appSource.slice(start, appSource.indexOf('\n});\n', start) + 4);

const LABELS = {
    en: {
        questions: ':count question|:count questions',
        ready: 'Ready',
        notReady: 'Not ready',
        needMoreQuestions: 'Add :count more question|Add :count more questions',
        completeMoreQuestions: 'Complete :count more question|Complete :count more questions',
        incompleteQuestions: ':count incomplete (:list)|:count incomplete (:list)',
        goToIncompleteQuestion: 'Go to question :number',
    },
    ru: {
        questions: ':count вопрос|:count вопроса|:count вопросов',
        ready: 'Готово',
        notReady: 'Не готово',
        needMoreQuestions: 'Добавьте ещё :count вопрос|Добавьте ещё :count вопроса|Добавьте ещё :count вопросов',
        completeMoreQuestions: 'Заполните ещё :count вопрос|Заполните ещё :count вопроса|Заполните ещё :count вопросов',
        incompleteQuestions: ':count вопрос не заполнен (№ :list)|:count вопроса не заполнены (№ :list)|:count вопросов не заполнено (№ :list)',
        goToIncompleteQuestion: 'К вопросу :number',
    },
};

function subjectForm(questions, { minQuestions = 5, maxQuestions = 10, locale = 'en', elements = {} } = {}) {
    const window = {};
    const document = { documentElement: { lang: 'uz' }, getElementById: (id) => elements[id] || null };
    vm.runInNewContext(factorySource, {
        window,
        document,
        questionImageReuse: () => ({}),
        isPlayableQuizQuestion,
        playableQuizQuestionCount,
        choosePlural,
    });
    const form = window.onlineQuizSubjectForm({ locale, minQuestions, maxQuestions, labels: LABELS[locale] });
    form.questions = questions.map((question, index) => ({ uid: index + 1, ...question }));

    return form;
}

const playable = (index) => ({ option_a: `a${index}`, option_b: `b${index}`, option_c: '', option_d: '', correct_option: 0 });
const incomplete = { option_a: '4', option_b: ' \t', option_c: '', option_d: '', correct_option: 0 };

describe('online quiz subject builder readiness', () => {
    it('counts only playable questions for the badge, the counter and the hint', () => {
        const questions = [0, 1, 2, 3].map(playable);
        const form = subjectForm(questions);

        assert.equal(form.isReadyForLive(), false);
        assert.equal(form.readinessLabel(), 'Not ready');
        assert.equal(form.questionsCountLabel(), '4 questions');
        assert.equal(form.readinessHint(), 'Add 1 more question');
        assert.equal(form.showIncompleteQuestions(), false);
    });

    it('is ready once the minimum of questions is playable', () => {
        const form = subjectForm([0, 1, 2, 3, 4].map(playable));

        assert.equal(form.isReadyForLive(), true);
        assert.equal(form.readinessLabel(), 'Ready');
        assert.equal(form.questionsCountLabel(), '5 questions');
        assert.equal(form.showIncompleteQuestions(), false);
    });

    it('asks to complete, and names, the stored rows that keep a full set from going live', () => {
        const questions = [0, 1, 2, 3].map(playable);
        questions.splice(2, 0, incomplete);
        const form = subjectForm(questions);

        assert.equal(form.questionsCountLabel(), '4 questions');
        assert.equal(form.readinessHint(), 'Complete 1 more question');
        assert.equal(form.showIncompleteQuestions(), true);
        assert.equal(form.incompleteQuestionsLabel(), '1 incomplete (3)');
        assert.equal(form.goToIncompleteLabel(), 'Go to question 3');
    });

    it('never reads like a free slot at the row limit: the counter counts playable rows and the note names the rest', () => {
        const questions = Array.from({ length: 10 }, (_, index) => playable(index));
        questions[6] = incomplete;
        questions[8] = { ...incomplete };
        const form = subjectForm(questions, { maxQuestions: 10 });

        assert.equal(form.atQuestionLimit(), true);
        assert.equal(form.isReadyForLive(), true);
        assert.equal(form.questionsCountLabel(), '8 questions');
        assert.doesNotMatch(form.questionsCountLabel(), /\//);
        assert.equal(form.showIncompleteQuestions(), true);
        assert.equal(form.incompleteQuestionsLabel(), '2 incomplete (7, 9)');
    });

    it('keeps the note away while a set is still being filled, once it is ready, and at the limit with nothing incomplete', () => {
        const filling = subjectForm([playable(0), playable(1), incomplete]);
        assert.equal(filling.showIncompleteQuestions(), false);
        assert.equal(filling.readinessHint(), 'Add 3 more questions');

        const ready = subjectForm([0, 1, 2, 3, 4].map(playable).concat([{ ...incomplete }]));
        assert.equal(ready.isReadyForLive(), true);
        assert.equal(ready.showIncompleteQuestions(), false);

        const full = subjectForm(Array.from({ length: 10 }, (_, index) => playable(index)), { maxQuestions: 10 });
        assert.equal(full.atQuestionLimit(), true);
        assert.equal(full.showIncompleteQuestions(), false);
    });

    it('lists at most five incomplete rows', () => {
        const questions = [...Array.from({ length: 7 }, () => ({ ...incomplete })), playable(1)];
        const form = subjectForm(questions);

        assert.equal(form.incompleteQuestionsLabel(), '7 incomplete (1, 2, 3, 4, 5, …)');
    });

    it('uses the Russian plural forms for the counter, the hint and the note', () => {
        const one = subjectForm([playable(0)], { locale: 'ru' });
        assert.equal(one.questionsCountLabel(), '1 вопрос');
        assert.equal(one.readinessHint(), 'Добавьте ещё 4 вопроса');

        const two = subjectForm([playable(0), playable(1)], { locale: 'ru' });
        assert.equal(two.questionsCountLabel(), '2 вопроса');
        assert.equal(two.readinessHint(), 'Добавьте ещё 3 вопроса');

        const legacy = subjectForm([playable(0), incomplete, incomplete, incomplete, incomplete, incomplete], { locale: 'ru' });
        assert.equal(legacy.questionsCountLabel(), '1 вопрос');
        assert.equal(legacy.readinessHint(), 'Заполните ещё 4 вопроса');
        assert.equal(legacy.incompleteQuestionsLabel(), '5 вопросов не заполнено (№ 2, 3, 4, 5, 6)');

        const none = subjectForm([incomplete, incomplete, incomplete, incomplete, incomplete], { locale: 'ru' });
        assert.equal(none.questionsCountLabel(), '0 вопросов');
        assert.equal(none.readinessHint(), 'Заполните ещё 5 вопросов');
    });

    it('takes the host to the first incomplete row: its first blank required answer, or the blank correct one', () => {
        const focused = [];
        const element = (id) => ({
            id,
            scrollIntoView: () => focused.push(`scroll:${id}`),
            focus: () => focused.push(`focus:${id}`),
        });
        const elements = Object.fromEntries(['onlineQuizOptionB-2', 'onlineQuizOptionC-3', 'onlineQuizOptionA-4'].map((id) => [id, element(id)]));
        const questions = [
            playable(0),
            { option_a: 'a', option_b: ' ', option_c: '', option_d: '', correct_option: 0 },
            { option_a: 'a', option_b: 'b', option_c: '', option_d: '', correct_option: 2 },
            { option_a: 'a', option_b: 'b', option_c: '', option_d: '', correct_option: null },
            playable(1),
        ];
        const form = subjectForm(questions, { elements });

        form.goToFirstIncompleteQuestion();
        assert.deepEqual(focused, ['scroll:onlineQuizOptionB-2', 'focus:onlineQuizOptionB-2']);
        assert.equal(form.questions[1].touchedFields.correct_option, true);

        form.questions[1].option_b = 'b';
        form.goToFirstIncompleteQuestion();
        assert.deepEqual(focused.slice(2), ['scroll:onlineQuizOptionC-3', 'focus:onlineQuizOptionC-3']);

        form.questions[2].option_c = 'c';
        form.goToFirstIncompleteQuestion();
        assert.deepEqual(focused.slice(4), ['scroll:onlineQuizOptionA-4', 'focus:onlineQuizOptionA-4']);
    });

    it('applies the server rule to each question', () => {
        const base = { option_a: '4', option_b: '5', option_c: '', option_d: '', correct_option: 0 };

        assert.equal(isPlayableQuizQuestion(base), true);
        assert.equal(isPlayableQuizQuestion({ ...base, correct_option: 2 }), false);
        assert.equal(isPlayableQuizQuestion({ ...base, option_b: '   ' }), false);
        assert.equal(isPlayableQuizQuestion({ ...base, correct_option: null }), false);
        assert.equal(isPlayableQuizQuestion({ ...base, option_d: '7', correct_option: 7 }), true);
        assert.equal(isPlayableQuizQuestion({ ...base, correct_option: '1' }), true);
        assert.equal(isPlayableQuizQuestion({ ...base, correct_option: -1 }), true);
        assert.equal(isPlayableQuizQuestion({ ...base, option_a: '', correct_option: -1 }), false);
        assert.doesNotThrow(() => playableQuizQuestionCount(null));
        assert.equal(playableQuizQuestionCount(null), 0);
    });
});

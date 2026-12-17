import './base.css';
import './learning.css';
import {GROUPS, LESSONS} from './lessons.js';
import {bootData, fillTemplate, h, icon, learningStrings, revealActiveTab, translator} from './dom.js';

const strings = learningStrings();
const t = translator(strings);
const boot = bootData();

function mountLearn(mount) {
    const completed = new Set((boot.data && boot.data.completed) || []);
    const total = LESSONS.length;
    const nextSlug = LESSONS.find((lesson) => !completed.has(lesson.slug));
    const done = LESSONS.filter((lesson) => completed.has(lesson.slug)).length;

    const progress = h('progress', {class: 'chess-progress', max: String(total), value: String(done), 'aria-label': t('learn.progress_label')});
    const summary = h(
        'div',
        {class: 'chess-learn__summary'},
        h('p', {class: 'chess-learn__count'}, t('learn.progress', {done, total})),
        progress,
    );

    const groups = GROUPS.map((group) => {
        const rows = LESSONS.filter((lesson) => lesson.group === group).map((lesson) => {
            const isDone = completed.has(lesson.slug);
            const isNext = nextSlug && nextSlug.slug === lesson.slug;
            const number = LESSONS.indexOf(lesson) + 1;
            return h(
                'li',
                {class: 'chess-lesson-row'},
                h(
                    'a',
                    {href: fillTemplate(boot.urls.lesson, lesson.slug), class: `chess-lesson-link${isDone ? ' is-done' : ''}${isNext ? ' is-next' : ''}`},
                    h('span', {class: 'chess-lesson-link__mark', 'aria-hidden': 'true'}, isDone ? icon('check') : String(number)),
                    h(
                        'span',
                        {class: 'chess-lesson-link__copy'},
                        h('span', {class: 'chess-lesson-link__title'}, t(`lessons.${lesson.slug}.title`)),
                        h('span', {class: 'chess-lesson-link__meta'}, t('learn.tasks', {count: lesson.tasks.length})),
                    ),
                    isDone ? h('span', {class: 'chess-lesson-link__state'}, t('learn.done')) : isNext ? h('span', {class: 'chess-lesson-link__state chess-lesson-link__state--next'}, t('learn.next')) : null,
                    icon('chevron-right', 'chess-lesson-link__chevron'),
                ),
            );
        });
        return h('section', {class: 'chess-learn__group', 'aria-labelledby': `chess-group-${group}`}, h('h2', {class: 'chess-learn__heading', id: `chess-group-${group}`}, t(`learn.groups.${group}`)), h('ol', {class: 'chess-lesson-list'}, rows));
    });

    mount.replaceChildren(h('div', {class: 'chess-learn'}, summary, ...groups));
}

const mount = document.querySelector('[data-chess-page="learn"]');
if (mount) {
    mountLearn(mount);
    revealActiveTab();
}

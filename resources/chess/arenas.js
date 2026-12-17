import './base.css';
import './online.css';
import {bootData, fillTemplate, h, revealActiveTab} from './dom.js';
import {emptyState, glyph, onlineTranslator, whenText} from './online-kit.js';

const boot = bootData();
const t = onlineTranslator();
const mount = document.querySelector('[data-chess-page="arenas"]');

function card(arena) {
    const when = arena.status === 'running' ? t('arenas.running_until', {time: whenText(arena.endsAt)}) : whenText(arena.startsAt);
    return h(
        'li',
        {class: 'chess-arenas__item'},
        h('span', {class: 'chess-card__glyph'}, glyph('trophy')),
        h('div', {class: 'chess-card__grow'}, h('p', {class: 'chess-card__title'}, arena.title), h('p', {class: 'chess-card__meta'}, t('arenas.meta', {when, control: arena.control, count: arena.players}))),
        h('a', {class: 'chess-btn chess-btn--soft', href: fillTemplate(boot.urls.arena, arena.id)}, t(arena.status === 'running' ? 'arenas.join' : 'arenas.open')),
    );
}

function group(key, items, emptyKey) {
    return h('section', {class: 'chess-arenas__group'}, h('h2', {class: 'chess-section-title'}, t(`arenas.${key}`)), items.length === 0 ? emptyState('trophy', t(emptyKey)) : h('ul', {class: 'chess-arenas__list'}, ...items.map(card)));
}

if (mount) {
    const data = boot.data;
    mount.replaceChildren(
        h('div', {class: 'chess-arenas'}, group('running', data.running || [], 'arenas.empty_running'), group('upcoming', data.upcoming || [], 'arenas.empty_upcoming'), group('past', data.past || [], 'arenas.empty_past')),
        h('p', {class: 'chess-arenas__note'}, t('arenas.note')),
    );
    revealActiveTab();
}

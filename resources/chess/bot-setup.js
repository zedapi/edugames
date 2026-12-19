import {LEVELS} from './bot-policy.js';
import {h, icon, postJson} from './dom.js';

const SETTINGS_KEY = 'chess-bot-settings';
const DEFAULTS = {level: 2, color: 'white', hint: true, warn: true, take: true, evalbar: true};

export function readBotSettings() {
    try {
        const saved = JSON.parse(window.localStorage.getItem(SETTINGS_KEY));
        if (saved && saved.level >= 1 && saved.level <= 6) {
            return saved;
        }
    } catch (error) {
        return null;
    }
    return null;
}

export function saveBotSettings(settings) {
    try {
        window.localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings));
    } catch (error) {
        return;
    }
}

export function pieceUse(code) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 40 40');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('class', 'chess-piece-icon');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', `/assets/chess/board/pieces.svg#${code}`);
    svg.append(use);
    return svg;
}

export function botGameUrl(boot, settings, color) {
    const query = new URLSearchParams({
        level: String(settings.level),
        color,
        hint: settings.hint ? '1' : '0',
        warn: settings.warn ? '1' : '0',
        take: settings.take ? '1' : '0',
        eval: settings.evalbar ? '1' : '0',
    });

    return `${boot.urls.bot}?${query.toString()}`;
}

export function createBotSetup({host, t, boot, idPrefix = 'chess-bot'}) {
    const state = {...DEFAULTS, ...(readBotSettings() || {})};
    const levelTextId = `${idPrefix}-level-text`;
    const levelTitleId = `${idPrefix}-level-title`;
    const colorTitleId = `${idPrefix}-color-title`;

    const levelText = h('p', {class: 'chess-setup__level-text', id: levelTextId, 'aria-live': 'polite'});
    const levelGroup = h('div', {class: 'chess-levels', role: 'radiogroup', 'aria-labelledby': levelTitleId});
    const colorGroup = h('div', {class: 'chess-choices', role: 'radiogroup', 'aria-labelledby': colorTitleId});

    levelGroup.replaceChildren(...LEVELS.map((entry) => {
        const input = h('input', {type: 'radio', name: `${idPrefix}-level`, value: String(entry.level), class: 'chess-levels__input', checked: state.level === entry.level});
        input.addEventListener('change', () => {
            state.level = entry.level;
            levelText.textContent = t(`bot.levels.${entry.level}.text`);
        });
        return h('label', {class: 'chess-levels__item'}, input, h('span', {class: 'chess-levels__face'}, h('span', {class: 'chess-levels__num'}, String(entry.level)), h('span', {class: 'chess-levels__name'}, t(`bot.levels.${entry.level}.name`))));
    }));
    levelText.textContent = t(`bot.levels.${state.level}.text`);

    colorGroup.replaceChildren(...[
        {value: 'white', label: t('bot.color_white'), piece: 'wk'},
        {value: 'black', label: t('bot.color_black'), piece: 'bk'},
        {value: 'random', label: t('bot.color_random'), piece: null},
    ].map((option) => {
        const input = h('input', {type: 'radio', name: `${idPrefix}-color`, value: option.value, class: 'chess-choice__input', checked: state.color === option.value});
        input.addEventListener('change', () => {
            state.color = option.value;
        });
        return h('label', {class: 'chess-choice'}, input, h('span', {class: 'chess-choice__face'}, option.piece ? pieceUse(option.piece) : icon('shuffle'), option.label));
    }));

    function switchRow(key, name, text) {
        const textId = `${idPrefix}-${key}-text`;
        const input = h('input', {type: 'checkbox', class: 'chess-switch__input', checked: Boolean(state[key]), 'aria-describedby': textId});
        input.addEventListener('change', () => {
            state[key] = input.checked;
        });
        return h('label', {class: 'chess-switch'}, h('span', {class: 'chess-switch__copy'}, h('span', {class: 'chess-switch__name'}, name), h('span', {class: 'chess-switch__text', id: textId}, text)), input);
    }

    const start = h('button', {type: 'button', class: 'chess-btn chess-btn--primary chess-btn--block', 'data-chess-setup-focus': 'computer'}, icon('play-circle'), t('bot.start'));
    start.addEventListener('click', async () => {
        const color = state.color === 'random' ? (Math.random() < 0.5 ? 'white' : 'black') : state.color;
        saveBotSettings(state);
        start.disabled = true;
        try {
            await postJson(boot.urls.botGames, {level: state.level, color});
        } catch (error) {
            start.disabled = false;
        }
        window.location.assign(botGameUrl(boot, state, color));
    });

    host.replaceChildren(
        h('h3', {class: 'chess-setup__title', id: levelTitleId}, t('bot.level_title')),
        levelGroup,
        levelText,
        h('h3', {class: 'chess-setup__title', id: colorTitleId}, t('bot.color_title')),
        colorGroup,
        h('h3', {class: 'chess-setup__title'}, t('bot.coach_title')),
        h('div', {class: 'chess-switches'}, switchRow('hint', t('bot.switch_hint'), t('bot.switch_hint_text')), switchRow('warn', t('bot.switch_warn'), t('bot.switch_warn_text')), switchRow('take', t('bot.switch_take'), t('bot.switch_take_text')), switchRow('evalbar', t('bot.switch_eval'), t('bot.switch_eval_text'))),
        h('div', {class: 'chess-setup__start'}, start),
    );

    return state;
}

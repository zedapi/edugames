import { createClosing } from './scene-closing.js';
import { createMatch } from './scene-match.js';
import { createOpening } from './scene-opening.js';
import { createTable } from './scene-table.js';
import { createParts, element, flag } from './show-parts.js';
import { LOCALES, MATCH_SCENES, translate } from './show-state.js';

const beat = (state) => [state.scene, state.locale, state.match?.number, state.match?.round, state.length].join('/');

function qrCode(locale) {
    const image = document.createElement('img');
    image.className = 'invite-code';
    image.width = 294;
    image.height = 294;
    image.alt = '';
    image.decoding = 'sync';
    image.src = `art/qr-${locale}.svg`;
    image.hidden = true;
    return image;
}

function createInvites(root) {
    const invites = [...root.querySelectorAll('[data-invite]')].map((holder) => {
        const ask = element('p', 'invite-ask');
        const scan = element('p', 'invite-scan');
        const codes = LOCALES.map(qrCode);
        holder.append(ask, ...codes, element('p', 'invite-site', 'edugames.uz'), scan);
        return { holder, ask, scan, codes };
    });
    return (locale, words) => invites.forEach(({ holder, ask, scan, codes }) => {
        if (flag(holder, 'locale', locale)) {
            codes.forEach((code, index) => { code.hidden = LOCALES[index] !== locale; });
            ask.textContent = words.invite;
            scan.textContent = words.scan;
        }
    });
}

export function createShowView(root) {
    const parts = createParts(root);
    const invite = createInvites(root);
    const match = createMatch(root, parts);
    const drawings = {
        opening: createOpening(root, parts),
        table: createTable(root, parts),
        closing: createClosing(root, parts),
        ...Object.fromEntries(MATCH_SCENES.map((scene) => [scene, match])),
    };
    let previous = null;

    function drawBar(state, words) {
        const { scene, match: game } = state;
        const asks = scene === 'question' || scene === 'answer';
        const isLast = game?.round === game?.rounds;
        const round = game?.extra ? words.extraQuestion : isLast ? words.lastQuestion : `${words.question} ${game?.round}/${game?.rounds}`;
        const titles = { opening: words.title, table: words.table, closing: state.closing?.champion ? words.finished : words.title };
        parts.writeFit('bar.title', asks ? round : titles[scene] || '', 56, 36);
        parts.write('bar.side', asks || scene === 'result' ? `${words.stages[game.stage]} · ${translate(words.match, { number: game.number })}` : '');
    }

    return function draw(state, words) {
        const isFresh = !previous || beat(previous) !== beat(state);
        if (document.documentElement.lang !== state.locale) {
            document.documentElement.lang = state.locale;
        }
        flag(root, 'scene', state.scene);
        root.classList.toggle('stage--fresh', isFresh);
        root.classList.toggle('stage--first', previous === null);
        invite(state.locale, words);
        drawBar(state, words);
        drawings[state.scene](state, words, { isFresh, previous });
        previous = state;
    };
}

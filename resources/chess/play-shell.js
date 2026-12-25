import {h, icon} from './dom.js';
import {createWideView} from './wide-view.js';
import {bindPressFeedback} from '../js/lib/press-feedback.js';

export function createMoveList(container, t) {
    function render(sans, lastIndex) {
        container.replaceChildren();
        if (sans.length === 0) {
            container.append(h('span', {class: 'chess-moves__empty'}, t('shell.no_moves')));
            return;
        }
        for (let index = 0; index < sans.length; index += 1) {
            if (index % 2 === 0) {
                container.append(h('span', {class: 'chess-moves__n'}, String(index / 2 + 1)));
            }
            container.append(h('span', {class: `chess-moves__m${index === lastIndex ? ' chess-moves__m--last' : ''}`}, sans[index]));
        }
        container.scrollLeft = container.scrollWidth;
        container.scrollTop = container.scrollHeight;
    }
    return {render};
}

export function createPlayShell(options) {
    const {mount, t, title, backUrl, backLabel, coach = false, menuItems = [], wide = true} = options;

    const wideNote = h('p', {class: 'chess-wide-note', hidden: true, role: 'status'}, t('shell.turn_phone'));
    const boardHost = h('div', {class: 'chess-board'});
    const live = h('div', {class: 'chess-sr', 'aria-live': 'polite'});
    const titleNode = h('h1', {class: 'chess-play__title'}, title);
    const menu = h('div', {class: 'chess-menu', role: 'menu', hidden: true});
    const menuButton = menuItems.length > 0
        ? h('button', {type: 'button', class: 'chess-icon-btn', 'aria-haspopup': 'menu', 'aria-expanded': 'false', 'aria-label': t('shell.more')}, icon('dots-horizontal'))
        : null;
    const wideEnter = h('button', {type: 'button', class: 'chess-icon-btn chess-wide-enter', 'aria-label': t('shell.wide_view'), title: t('shell.wide_view')}, icon('fullscreen-enter'));
    const wideExit = h('button', {type: 'button', class: 'chess-icon-btn chess-wide-exit', 'aria-label': t('shell.leave_wide_view'), title: t('shell.leave_wide_view')}, icon('fullscreen-exit'));

    const head = h(
        'div',
        {class: 'chess-play__head'},
        h('a', {href: backUrl, class: 'chess-icon-btn', 'aria-label': backLabel, title: backLabel}, icon('chevron-left')),
        titleNode,
        wide ? wideEnter : null,
        wide ? wideExit : null,
        menuButton,
        menu,
    );

    const top = h('div', {class: 'chess-play__top'});
    const bottom = h('div', {class: 'chess-play__bottom'});
    const coachBox = h('div', {class: 'chess-play__coach'});
    const moves = h('div', {class: 'chess-play__moves chess-moves', role: 'region', tabindex: '0', 'aria-label': t('shell.moves')});
    const actions = h('div', {class: 'chess-play__actions'});

    const root = h(
        'div',
        {class: `chess-play${coach ? ' chess-play--coach' : ''}`},
        head,
        top,
        h('div', {class: 'chess-play__board'}, boardHost),
        bottom,
        coachBox,
        moves,
        actions,
        live,
    );

    mount.replaceChildren(root);
    bindPressFeedback(actions, '.chess-btn');
    root.insertBefore(wideNote, actions);
    wideNote.style.gridArea = 'actions';
    wideNote.style.margin = '0 0.75rem';

    function closeMenu() {
        menu.hidden = true;
        if (menuButton) {
            menuButton.setAttribute('aria-expanded', 'false');
        }
    }

    menuItems.forEach((item) => {
        const read = () => (typeof item.state === 'function' ? item.state() : item);
        const button = h('button', {
            type: 'button',
            class: 'chess-menu__item',
            role: 'menuitem',
            onClick: () => {
                closeMenu();
                item.run();
                paint();
            },
        });
        const paint = () => {
            const current = read();
            button.replaceChildren(icon(current.icon), current.label);
        };
        paint();
        menu.append(button);
    });

    if (menuButton) {
        menuButton.addEventListener('click', () => {
            const open = menu.hidden;
            menu.hidden = !open;
            menuButton.setAttribute('aria-expanded', String(open));
            if (open) {
                menu.querySelector('button').focus();
            }
        });
        root.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !menu.hidden) {
                closeMenu();
                menuButton.focus();
            }
        });
        document.addEventListener('click', (event) => {
            if (!menu.hidden && !head.contains(event.target)) {
                closeMenu();
            }
        });
    }

    let wideView = null;
    if (wide) {
        wideView = createWideView({
            onChange: ({fullscreen}) => {
                wideExit.setAttribute('aria-pressed', String(fullscreen));
            },
        });
        wideEnter.addEventListener('click', async () => {
            const outcome = await wideView.enter();
            wideNote.hidden = !outcome.needsTurn;
            if (outcome.needsTurn) {
                wideNote.textContent = t('shell.turn_phone');
            }
        });
        wideExit.addEventListener('click', () => {
            wideView.exit();
            wideNote.hidden = true;
        });
        window.matchMedia('(orientation: landscape)').addEventListener('change', () => {
            wideNote.hidden = true;
        });
    }

    return {
        root,
        head,
        titleNode,
        top,
        bottom,
        boardArea: root.querySelector('.chess-play__board'),
        coachBox,
        moves,
        actions,
        boardHost,
        live,
        setTitle(text) {
            titleNode.textContent = text;
        },
        announce(text) {
            live.textContent = '';
            window.setTimeout(() => {
                live.textContent = text;
            }, 40);
        },
        destroy() {
            if (wideView) {
                wideView.destroy();
            }
        },
    };
}

export function strip({name, meta, you = false, initial, turn = null}) {
    const turnBadge = turn ? h('span', {class: 'chess-strip__turn', hidden: true}, turn) : null;
    const metaNode = h('p', {class: 'chess-strip__meta'}, meta || '');
    const node = h(
        'div',
        {class: 'chess-strip'},
        h('span', {class: `chess-avatar${you ? ' chess-avatar--you' : ''}`, 'aria-hidden': 'true'}, initial),
        h('div', {class: 'chess-strip__text'}, h('p', {class: 'chess-strip__name'}, name), metaNode),
        turnBadge,
    );
    return {
        node,
        setMeta(text) {
            metaNode.textContent = text;
        },
        showTurn(visible) {
            if (turnBadge) {
                turnBadge.hidden = !visible;
            }
        },
    };
}

export function coachCard({icon: iconName = 'lightbulb', title, text, variant = '', buttons = []}) {
    const body = h('div', {class: 'chess-coach__body'});
    if (title) {
        body.append(h('p', {class: 'chess-coach__title'}, title));
    }
    if (text) {
        body.append(h('p', {class: 'chess-coach__text'}, text));
    }
    if (buttons.length > 0) {
        body.append(h('div', {class: 'chess-coach__buttons'}, buttons));
    }
    return h(
        'div',
        {class: `chess-coach${variant ? ` chess-coach--${variant}` : ''}`},
        h('span', {class: 'chess-coach__icon'}, icon(iconName)),
        body,
    );
}

const HIDE_AFTER_MS = 400;
const SHIELD_MS = 400;
const SHIELDED_EVENTS = ['pointerdown', 'pointerup', 'mousedown', 'mouseup', 'touchstart', 'touchend', 'click'];
const HELD_KEYS = ['Enter', ' '];
const PAGE_CONTROLS = '[data-settings-page], [data-settings-back], [data-settings-close]';
let dropShield = null;

const swallow = (event) => {
    event.preventDefault();
    event.stopPropagation();
};

const holdOnce = (event) => {
    if (event.repeat && HELD_KEYS.includes(event.key)) {
        event.preventDefault();
    }
};

function raiseShield(before, after) {
    dropShield?.();

    const shield = document.createElement('div');
    const left = Math.min(before.left, after.left);
    const top = Math.min(before.top, after.top);

    shield.setAttribute('aria-hidden', 'true');
    shield.setAttribute('data-settings-shield', '');
    Object.assign(shield.style, {
        position: 'fixed',
        zIndex: '2147483647',
        left: `${left}px`,
        top: `${top}px`,
        width: `${Math.max(before.right, after.right) - left}px`,
        height: `${Math.max(before.bottom, after.bottom) - top}px`,
    });
    SHIELDED_EVENTS.forEach((type) => shield.addEventListener(type, swallow, { passive: false }));
    (fullscreenElement() ?? document.body).append(shield);

    const timer = window.setTimeout(() => dropShield?.(), SHIELD_MS);

    dropShield = () => {
        window.clearTimeout(timer);
        shield.remove();
        dropShield = null;
    };
}

export function setSwitch(button, on) {
    button?.setAttribute('aria-checked', on ? 'true' : 'false');
}

const fullscreenElement = () => (document.fullscreenElement === undefined ? document.webkitFullscreenElement : document.fullscreenElement);

export function bindFullscreenSwitch(button, { target = document.documentElement, onChange = null } = {}) {
    if (! button) {
        return;
    }

    const sync = () => {
        setSwitch(button, Boolean(fullscreenElement()));
        button.hidden = ! (document.fullscreenEnabled ?? document.webkitFullscreenEnabled);
    };

    button.addEventListener('click', async () => {
        try {
            if (! fullscreenElement()) {
                await (target.requestFullscreen ? target.requestFullscreen({ navigationUI: 'hide' }) : target.webkitRequestFullscreen());
            } else {
                await (document.exitFullscreen ? document.exitFullscreen() : document.webkitExitFullscreen());
            }
        } catch {}

        sync();
    });

    const changed = () => {
        sync();
        onChange?.(Boolean(fullscreenElement()));
    };

    document.addEventListener('fullscreenchange', changed);
    document.addEventListener('webkitfullscreenchange', changed);

    sync();
}

export function createSettingsCard({ cluster, toggle, panel, keepsOpen = '', holdsOpen = null, onOpenChange = null }) {
    let open = false;
    let hideTimer = null;
    let page = null;

    const putAway = () => {
        if (! page) {
            return null;
        }

        const { row, target } = page;

        page = null;
        panel.removeAttribute('data-settings-view');
        target.hidden = true;
        row.setAttribute('aria-expanded', 'false');

        return row;
    };

    const openPage = (row) => {
        const target = panel.querySelector(`#${row.getAttribute('aria-controls')}`);

        if (! target) {
            return;
        }

        page = { row, target };
        panel.setAttribute('data-settings-view', 'page');
        panel.scrollTop = 0;
        target.hidden = false;
        row.setAttribute('aria-expanded', 'true');
        target.querySelector('[data-settings-back]')?.focus({ preventScroll: true });
    };

    const hideAfterCollapse = () => {
        const finish = () => {
            window.clearTimeout(hideTimer);
            hideTimer = null;
            panel.removeEventListener('transitionend', onTransitionEnd);

            if (! open) {
                panel.hidden = true;
            }
        };
        const onTransitionEnd = (event) => {
            if (event.target === panel && event.propertyName === 'opacity') {
                finish();
            }
        };

        panel.addEventListener('transitionend', onTransitionEnd);
        hideTimer = window.setTimeout(finish, HIDE_AFTER_MS);
    };

    const setOpen = (next) => {
        if (! cluster || ! toggle || ! panel) {
            return;
        }

        if (! next && ! open && panel.hidden) {
            return;
        }

        const changed = open !== Boolean(next);

        open = Boolean(next);

        if (changed && open) {
            putAway();
        }

        if (! open) {
            page?.row.setAttribute('aria-expanded', 'false');
        }

        window.clearTimeout(hideTimer);
        hideTimer = null;
        panel.hidden = false;
        panel.style.removeProperty('display');
        panel.setAttribute('aria-hidden', open ? 'false' : 'true');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (changed || open) {
            onOpenChange?.(open);
        }

        panel.inert = false;

        if (open) {
            window.requestAnimationFrame(() => {
                window.requestAnimationFrame(() => {
                    if (! open) {
                        return;
                    }

                    cluster.classList.add('is-open');
                    cluster.classList.remove('is-collapsed');
                });
            });

            return;
        }

        cluster.classList.remove('is-open');
        cluster.classList.add('is-collapsed');

        if (panel.contains(document.activeElement)) {
            toggle.focus({ preventScroll: true });
        }

        panel.inert = true;

        hideAfterCollapse();
    };

    const card = {
        get isOpen() {
            return open;
        },
        setOpen,
        toggle: () => setOpen(! open),
        closePage: () => {
            putAway();
        },
    };

    if (! cluster || ! toggle || ! panel) {
        return card;
    }

    toggle.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        setOpen(! open);
    });

    const shielded = (event, change) => {
        const before = event.detail > 0 ? panel.getBoundingClientRect() : null;

        change();

        if (before) {
            raiseShield(before, panel.getBoundingClientRect());
        }
    };

    panel.addEventListener('click', (event) => {
        const row = event.target.closest?.('[data-settings-page]');

        if (row) {
            shielded(event, () => openPage(row));
        } else if (event.target.closest?.('[data-settings-back]')) {
            shielded(event, () => putAway()?.focus());
        } else if (event.target.closest?.('[data-settings-close]')) {
            shielded(event, () => setOpen(false));
        }
    });

    toggle.addEventListener('keydown', holdOnce, true);
    panel.addEventListener('keydown', (event) => {
        if (event.target.closest?.(PAGE_CONTROLS)) {
            holdOnce(event);
        }
    }, true);

    document.addEventListener('click', (event) => {
        if (open && ! cluster.contains(event.target) && ! (keepsOpen && event.target.closest?.(keepsOpen)) && ! holdsOpen?.(event)) {
            setOpen(false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && open && ! holdsOpen?.(event)) {
            event.preventDefault();

            if (page) {
                putAway().focus();
            } else {
                setOpen(false);
            }
        }
    }, true);

    return card;
}

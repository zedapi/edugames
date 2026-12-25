import '../css/guest-gate.css';
import '../css/grouping-game.css';
import { goHomeOrBack } from './lib/home-nav.js';
import { renderRich } from './lib/render-rich.js';
import { trapDialogFocus } from './lib/modal-focus.js';
import { ignoreEarlyPresses } from './lib/result-window.js';
import { isCsrfMismatch, sendWithCsrfRetry } from './lib/csrf-session.js';
import './lib/play-record.js';

const shuffle = (items) => {
    const copy = [...items];

    for (let index = copy.length - 1; index > 0; index -= 1) {
        const swap = Math.floor(Math.random() * (index + 1));
        [copy[index], copy[swap]] = [copy[swap], copy[index]];
    }

    return copy;
};

const CHECK_TIMEOUT_MS = 15000;
const DRAG_SLOP = 6;
const SCROLL_SLOP = 10;
const HOLD_MS = 200;
const EDGE_REST_MS = 400;
const EDGE_REST_SLACK_PX = 8;
const TONES = ['emerald', 'blue', 'violet', 'amber', 'rose', 'cyan', 'lime', 'orange'];
const PHOTO_SIZES = '(max-height: 479.98px) 44px, (min-width: 1024px) 32rem, calc(50vw - 1.5rem)';
const GROWN_SIZES = '(min-height: 480px) max(32rem, calc(178vh - 44rem))';
const THUMB_SIZES = '(min-width: 1024px) and (min-height: 480px) 20rem, 44px';

const cardSizeFor = (elements) => {
    const longest = elements.reduce((length, element) => Math.max(length, [...String(element.text || '')].length), 0);
    const atLeastShort = elements.some((element) => element.type === 'image' || String(element.text || '').includes('`'));

    if (longest > 90) return 'l';
    if (longest > 28) return 'm';

    return longest > 10 || atLeastShort ? 's' : 'xs';
};

const refusalFor = (response) => {
    if (!response) return 'request_failed';

    return response.status >= 400 && response.status < 500 && ![408, 429].includes(response.status)
        ? 'check_stale'
        : 'check_unavailable';
};

const overflows = (node) => Boolean(node) && node.scrollHeight > node.clientHeight + 1;

const fetchWithTimeout = async (url, options = {}) => {
    const controller = new AbortController();
    const timeoutId = window.setTimeout(() => controller.abort(), CHECK_TIMEOUT_MS);

    try {
        const response = await fetch(url, {
            ...options,
            signal: options.signal ?? controller.signal,
        });
        let payload = null;

        if (response.ok) {
            try {
                payload = await response.json();
            } catch (error) {
                if (!(error instanceof SyntaxError)) throw error;
            }
        }

        return { response, payload };
    } finally {
        window.clearTimeout(timeoutId);
    }
};

class GroupingGame {
    constructor(root, payload) {
        this.root = root;
        this.groups = Array.isArray(payload.groups) ? payload.groups : [];
        this.elements = Array.isArray(payload.elements) ? payload.elements : [];
        this.labels = payload.labels || {};
        this.checkUrl = String(root.dataset.checkUrl || '');
        this.statementDay = String(payload.statement_day || '');
        this.assignments = new Map();
        this.results = new Map();
        this.selectedId = null;
        this.checking = false;
        this.sound = true;
        this.round = 0;
        this.pointerDrag = null;
        this.suppressClickUntil = 0;
        this.releaseModalFocus = null;
        this.modalOpenedAt = 0;
        this.won = false;
        this.viewControlsOpen = false;
        this.viewPanelHideTimer = null;
        this.notice = null;
        this.layoutFrame = null;
        this.nodes = {
            bar: root.querySelector('[data-group-bar]'),
            groups: root.querySelector('[data-group-grid]'),
            cards: root.querySelector('[data-card-pool]'),
            progress: root.querySelector('[data-progress]'),
            progressBar: root.querySelector('[data-progress-bar]'),
            correct: root.querySelector('[data-correct]'),
            mistakes: root.querySelector('[data-mistakes]'),
            remaining: root.querySelector('[data-remaining]'),
            live: root.querySelector('[data-live]'),
            modal: root.querySelector('[data-modal]'),
            empty: root.querySelector('[data-empty]'),
            actions: root.querySelector('[data-actions]'),
            note: root.querySelector('[data-note]'),
            noteIcon: root.querySelector('[data-note-icon]'),
            noteText: root.querySelector('[data-note-text]'),
            check: root.querySelector('[data-check]'),
            checkIcon: root.querySelector('[data-check-icon]'),
            checkLabel: root.querySelector('[data-check-label]'),
            returnSelected: root.querySelector('[data-return-selected]'),
            pool: root.querySelector('[data-pool]'),
            stage: root.querySelector('[data-stage]'),
            viewControls: root.querySelector('[data-view-controls]'),
            viewSettings: root.querySelector('[data-view-settings]'),
            viewPanel: root.querySelector('[data-view-panel]'),
        };
        this.iconTemplates = new Map(
            [...root.querySelectorAll('[data-icon-template]')]
                .map((template) => [template.dataset.iconTemplate, template]),
        );
    }

    icon(name) {
        const template = this.iconTemplates.get(name);

        return template ? template.content.cloneNode(true) : document.createDocumentFragment();
    }

    init() {
        this.bindViewControls();
        this.bindFullscreen();
        this.bindSound();
        this.root.querySelector('[data-home]')?.addEventListener('click', () => goHomeOrBack(this.root.dataset.homeUrl));
        this.setViewControlsOpen(false);

        if (this.groups.length < 2 || this.elements.length < 2) {
            this.nodes.stage?.setAttribute('hidden', 'hidden');
            this.nodes.actions?.setAttribute('hidden', 'hidden');
            this.nodes.empty.hidden = false;

            return;
        }

        this.root.dataset.cardSize = cardSizeFor(this.elements);
        this.root.dataset.total = String(this.groups.length);
        this.root.dataset.layout = this.groups.length === 2 ? 'two' : (this.groups.length < 5 ? 'few' : 'many');
        this.root.dataset.photos = this.groups.some((group) => group.background_url) ? 'true' : 'false';
        this.bindControls();
        this.restart();
        this.watchLayout();
        document.fonts?.ready.then(() => this.scheduleLayout());
    }

    bindControls() {
        this.root.querySelector('[data-restart]')?.addEventListener('click', () => this.restart());
        const { modal } = this.nodes;
        if (modal) ignoreEarlyPresses(modal, () => (modal.hidden ? Infinity : performance.now() - this.modalOpenedAt));
        this.root.querySelector('[data-play-again]')?.addEventListener('click', () => this.playAgain());
        this.root.querySelector('[data-modal-close]')?.addEventListener('click', () => this.closeModal());
        this.nodes.check?.addEventListener('click', () => {
            if (this.won) this.playAgain();
            else void this.checkAnswers();
        });
        this.nodes.returnSelected?.addEventListener('click', () => {
            const id = this.selectedId;
            if (id === null) return;

            this.returnToPool(id);
            this.cardFor(id)?.focus();
        });
        [this.nodes.cards, this.nodes.groups].forEach((container) => {
            container?.addEventListener('touchmove', (event) => {
                if (this.pointerDrag?.active && event.cancelable) event.preventDefault();
            }, { passive: false });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && this.nodes.modal && !this.nodes.modal.hidden) this.closeModal();
            else if (event.key === 'Escape' && this.viewControlsOpen) this.setViewControlsOpen(false);
        });
    }

    bindViewControls() {
        this.nodes.viewSettings?.addEventListener('click', (event) => {
            event.stopPropagation();
            this.setViewControlsOpen(!this.viewControlsOpen);
        });

        this.nodes.viewPanel?.addEventListener('click', (event) => event.stopPropagation());

        document.addEventListener('click', (event) => {
            if (!this.viewControlsOpen) return;
            if (!this.nodes.viewControls?.contains(event.target)) this.setViewControlsOpen(false);
        });
    }

    setViewControlsOpen(open) {
        this.viewControlsOpen = Boolean(open);
        this.nodes.viewSettings?.setAttribute('aria-expanded', this.viewControlsOpen ? 'true' : 'false');
        this.nodes.viewPanel?.setAttribute('aria-hidden', this.viewControlsOpen ? 'false' : 'true');
        window.clearTimeout(this.viewPanelHideTimer);

        if (this.viewControlsOpen) {
            if (this.nodes.viewPanel) this.nodes.viewPanel.hidden = false;
            // The first frame latches the collapsed styles, so the reveal animates.
            window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
                if (!this.viewControlsOpen) return;
                this.nodes.viewControls?.classList.add('is-open');
                this.nodes.viewControls?.classList.remove('is-collapsed');
            }));

            return;
        }

        this.nodes.viewControls?.classList.remove('is-open');
        this.nodes.viewControls?.classList.add('is-collapsed');
        this.viewPanelHideTimer = window.setTimeout(() => {
            if (!this.viewControlsOpen && this.nodes.viewPanel) this.nodes.viewPanel.hidden = true;
        }, 320);
    }

    bindFullscreen() {
        this.root.querySelector('[data-fullscreen]')?.addEventListener('click', async () => {
            try {
                if (document.fullscreenElement) await document.exitFullscreen();
                else await document.documentElement.requestFullscreen();
            } catch {
                return;
            }
        });
        document.addEventListener('fullscreenchange', () => {
            const button = this.root.querySelector('[data-fullscreen]');
            const active = Boolean(document.fullscreenElement);
            const label = active ? this.labels.exit_fullscreen : this.labels.fullscreen;

            if (button) button.dataset.fullscreenState = active ? 'exit' : 'enter';
            button?.setAttribute('aria-label', label);
            button?.setAttribute('title', label);
            this.scheduleLayout();
        });
    }

    bindSound() {
        this.root.querySelector('[data-sound]')?.addEventListener('click', (event) => {
            this.sound = !this.sound;
            const label = this.sound ? this.labels.sound_on : this.labels.sound_off;

            event.currentTarget.dataset.soundState = this.sound ? 'on' : 'off';
            event.currentTarget.setAttribute('aria-pressed', this.sound ? 'true' : 'false');
            event.currentTarget.setAttribute('aria-label', label);
            event.currentTarget.setAttribute('title', label);
        });
    }

    restart() {
        this.cleanupPointerDrag();
        this.round += 1;
        this.assignments.clear();
        this.results.clear();
        this.selectedId = null;
        this.checking = false;
        this.notice = null;
        this.won = false;
        this.closeModal(false);
        this.renderGroups();
        this.renderCards(shuffle(this.elements));
        this.updateInterface();
    }

    playAgain() {
        this.restart();
        this.nodes.cards.querySelector('.gg-card')?.focus();
    }

    photoSizes() {
        const from = { 2: 1024, 3: 1280 }[this.groups.length];

        return from ? `(min-width: ${from}px) and ${GROWN_SIZES}, ${PHOTO_SIZES}` : PHOTO_SIZES;
    }

    renderGroups() {
        this.nodes.bar.replaceChildren();
        this.nodes.groups.replaceChildren();
        const photoSizes = this.photoSizes();

        this.groups.forEach((group) => {
            const many = this.root.dataset.layout === 'many';

            const tile = document.createElement('button');
            tile.type = 'button';
            tile.className = 'gg-tile';
            tile.append(
                many ? this.blankMedia() : this.groupMedia(group, photoSizes),
                this.groupName(group, 'gg-tile__name'),
                this.groupCount(),
            );
            this.bindGroupTarget(tile, group);
            this.nodes.bar.append(tile);

            const panel = document.createElement('article');
            panel.className = 'gg-group';
            const heading = document.createElement('h2');
            const target = document.createElement('button');
            target.type = 'button';
            target.className = 'gg-group__target';
            target.append(
                this.groupMedia(group, many ? THUMB_SIZES : photoSizes),
                this.groupName(group, 'gg-group__title'),
                this.groupCount(),
            );
            heading.append(target);
            const placed = document.createElement('div');
            placed.className = 'gg-group__placed';
            placed.dataset.groupPlaced = '';
            panel.append(heading, placed);
            this.bindGroupTarget(panel, group);
            this.nodes.groups.append(panel);
        });
    }

    bindGroupTarget(node, group) {
        node.dataset.groupKey = String(group.key || '');
        node.dataset.tone = TONES.includes(group.color) ? group.color : TONES[0];
        node.addEventListener('click', (event) => {
            if (Date.now() < this.suppressClickUntil || event.target.closest('.gg-card')) return;
            if (this.selectedId !== null) this.moveCard(this.selectedId, node.dataset.groupKey);
            else if (!this.isReady()) this.showNotice('start');
        });
    }

    groupMedia(group, sizes) {
        if (!group.background_url) return this.blankMedia();

        const image = document.createElement('img');
        image.className = 'gg-media';
        image.alt = '';
        image.decoding = 'async';
        image.draggable = false;
        image.addEventListener('error', () => image.replaceWith(this.blankMedia()), { once: true });
        if (group.background_srcset) {
            image.sizes = sizes;
            image.srcset = String(group.background_srcset);
        }
        if (sizes === THUMB_SIZES) image.loading = 'lazy';
        image.src = String(group.background_url);

        return image;
    }

    blankMedia() {
        const blank = document.createElement('span');
        blank.className = 'gg-media gg-media--blank';
        blank.setAttribute('aria-hidden', 'true');
        blank.append(this.icon('group'));

        return blank;
    }

    groupName(group, className) {
        const name = document.createElement('span');
        name.className = className;
        renderRich(name, String(group.name || ''), { displayAuto: true });

        return name;
    }

    groupCount() {
        const count = document.createElement('span');
        count.className = 'gg-count';
        count.textContent = '0';
        count.dataset.groupCount = '';

        return count;
    }

    cardFor(id) {
        return this.root.querySelector(`[data-element-id="${id}"]`);
    }

    renderCards(cards) {
        this.nodes.cards.replaceChildren();

        cards.forEach((element, index) => {
            const number = String(index + 1);
            const card = document.createElement('button');
            card.type = 'button';
            card.className = 'gg-card';
            card.dataset.elementId = String(element.id);
            card.dataset.label = String(element.text || '');
            card.setAttribute('aria-pressed', 'false');

            if (element.type === 'image' && element.image_unavailable) {
                const wrapper = document.createElement('span');
                wrapper.className = 'gg-card__unavailable';

                const caption = String(element.text || '');
                if (caption !== '') {
                    const captionNode = document.createElement('span');
                    captionNode.className = 'gg-card__unavailable-caption';
                    captionNode.textContent = caption;
                    wrapper.appendChild(captionNode);
                }

                const note = document.createElement('span');
                note.className = 'gg-card__image-unavailable';
                note.textContent = String(this.labels.image_unavailable || '');
                wrapper.appendChild(note);
                card.appendChild(wrapper);
            } else if (element.type === 'image' && element.image_url) {
                const image = document.createElement('img');
                if (element.image_srcset) {
                    image.srcset = String(element.image_srcset);
                    image.sizes = '10rem';
                }
                image.addEventListener('error', () => {
                    let name = card.querySelector('.gg-card__label');

                    if (!name) {
                        name = document.createElement('span');
                        name.className = 'gg-card__label';
                        name.textContent = number;
                        image.after(name);
                    }

                    name.after(this.unavailableNote());
                    image.remove();
                }, { once: true });
                image.src = String(element.image_url);
                image.alt = String(element.text || '');
                image.draggable = false;
                card.classList.add('is-picture');
                card.append(image);

                if (element.text) {
                    const caption = document.createElement('span');
                    caption.className = 'gg-card__label';
                    renderRich(caption, String(element.text), { displayAuto: true });
                    card.append(caption);
                }
            } else {
                const label = document.createElement('span');
                label.className = 'gg-card__label';
                renderRich(label, String(element.text || ''), { displayAuto: true });
                card.append(label);
            }

            if (element.type === 'image' && !element.text) {
                card.dataset.name = this.interpolate(this.labels.card_number, { number });
                card.dataset.label = card.dataset.name;
                card.setAttribute('aria-label', card.dataset.name);
            }

            const status = document.createElement('span');
            status.className = 'gg-card__status';
            status.setAttribute('aria-hidden', 'true');
            card.append(status);
            card.addEventListener('click', (event) => {
                if (Date.now() < this.suppressClickUntil) {
                    event.preventDefault();

                    return;
                }

                this.selectCard(Number(element.id));
            });
            card.addEventListener('contextmenu', (event) => {
                if (this.pointerDrag?.card === card) event.preventDefault();
            });
            this.bindPointerDrag(card, Number(element.id));
            this.nodes.cards.append(card);
        });
    }

    unavailableNote() {
        const note = document.createElement('span');
        note.className = 'gg-card__image-unavailable';
        note.textContent = String(this.labels.image_unavailable || '');

        return note;
    }

    bindPointerDrag(card, id) {
        card.addEventListener('pointerdown', (event) => {
            if (!event.isPrimary || this.checking) return;
            if (event.pointerType === 'mouse' && event.button !== 0) return;

            this.cleanupPointerDrag();
            const drag = {
                pointerId: event.pointerId,
                id,
                card,
                startX: event.clientX,
                startY: event.clientY,
                sharesScroll: event.pointerType === 'touch' && card.closest('[data-scrolls]') !== null,
                active: false,
                moved: false,
                ghost: null,
                target: null,
                lastX: event.clientX,
                lastY: event.clientY,
                holdTimer: null,
                frame: null,
                rest: null,
            };
            this.pointerDrag = drag;
            card.setPointerCapture?.(event.pointerId);

            if (drag.sharesScroll) {
                drag.holdTimer = window.setTimeout(() => {
                    if (this.pointerDrag !== drag || drag.active) return;
                    this.activatePointerDrag(drag);
                    this.requestDragFrame();
                }, HOLD_MS);
            }
        });
        card.addEventListener('pointermove', (event) => {
            const drag = this.pointerDrag;
            if (!drag || drag.pointerId !== event.pointerId) return;

            drag.lastX = event.clientX;
            drag.lastY = event.clientY;
            const across = Math.abs(event.clientX - drag.startX);
            const distance = Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY);
            drag.moved = drag.moved || distance >= DRAG_SLOP;

            if (!drag.active) {
                if (drag.sharesScroll) {
                    if (across <= DRAG_SLOP || across <= Math.abs(event.clientY - drag.startY)) {
                        if (distance >= SCROLL_SLOP) this.cleanupPointerDrag();

                        return;
                    }
                } else if (distance < DRAG_SLOP) {
                    return;
                }
                this.activatePointerDrag(drag);
            }

            event.preventDefault();
            this.requestDragFrame();
        });
        card.addEventListener('pointerup', (event) => {
            const drag = this.pointerDrag;
            if (!drag || drag.pointerId !== event.pointerId) return;

            if (!drag.active || !drag.moved) {
                this.cleanupPointerDrag();

                return;
            }

            event.preventDefault();
            drag.lastX = event.clientX;
            drag.lastY = event.clientY;
            this.updatePointerTarget(event.clientX, event.clientY);
            const target = drag.target;
            this.suppressClickUntil = Date.now() + 350;
            this.cleanupPointerDrag();

            if (target?.matches('[data-group-key]')) this.moveCard(id, target.dataset.groupKey);
            else if (target?.matches('[data-pool]')) this.returnToPool(id);
        });
        card.addEventListener('pointercancel', () => this.cleanupPointerDrag());
    }

    activatePointerDrag(drag) {
        const rect = drag.card.getBoundingClientRect();
        const ghost = drag.card.cloneNode(true);
        ghost.removeAttribute('id');
        ghost.removeAttribute('data-element-id');
        ghost.classList.add('gg-drag-ghost');
        ghost.style.width = `${rect.width}px`;
        ghost.style.height = `${rect.height}px`;
        ghost.style.transform = `translate3d(${drag.lastX}px, ${drag.lastY}px, 0) translate(-50%, -50%)`;
        this.root.append(ghost);
        drag.active = true;
        drag.ghost = ghost;
        drag.card.classList.add('is-dragging');
        this.root.classList.add('is-pointer-dragging', 'is-receiving');
        this.updateGroupLabels();
    }

    requestDragFrame() {
        const drag = this.pointerDrag;
        if (drag?.active && drag.frame === null) {
            drag.frame = requestAnimationFrame(() => this.runDragFrame());
        }
    }

    runDragFrame() {
        const drag = this.pointerDrag;
        if (!drag?.active) return;

        drag.frame = null;
        const { lastX, lastY } = drag;

        if (drag.ghost) {
            drag.ghost.style.transform = `translate3d(${lastX}px, ${lastY}px, 0) translate(-50%, -50%)`;
        }
        this.updatePointerTarget(lastX, lastY);

        const scroll = drag.moved ? this.autoScrollFor(lastX, lastY) : null;

        if (!scroll) {
            drag.rest = null;

            return;
        }

        const resting = drag.rest?.node === scroll.node
            && Math.hypot(lastX - drag.rest.x, lastY - drag.rest.y) <= EDGE_REST_SLACK_PX;

        if (!resting) drag.rest = { node: scroll.node, x: lastX, y: lastY, since: performance.now() };

        if (performance.now() - drag.rest.since >= EDGE_REST_MS) {
            const before = scroll.node.scrollTop;
            scroll.node.scrollBy({ top: scroll.direction * 12, left: 0, behavior: 'auto' });
            if (scroll.node.scrollTop === before) return;
        }

        drag.frame = requestAnimationFrame(() => this.runDragFrame());
    }

    isStacked() {
        return getComputedStyle(this.nodes.bar).display !== 'none';
    }

    autoScrollFor(x, y) {
        let node;
        let top;
        let bottom;

        if (this.isStacked()) {
            const bar = this.nodes.bar.getBoundingClientRect();

            if (y >= bar.top && y <= bar.bottom) {
                node = this.nodes.bar;
                ({ top, bottom } = bar);
            } else {
                node = this.nodes.stage;
                top = bar.bottom;
                bottom = node.getBoundingClientRect().bottom;
            }
        } else {
            node = x >= this.nodes.groups.getBoundingClientRect().left ? this.nodes.groups : this.nodes.pool;
            ({ top, bottom } = node.getBoundingClientRect());
        }

        if (!overflows(node)) return null;

        const edge = Math.min(40, (bottom - top) / 6);
        const direction = y < top + edge ? -1 : (y > bottom - edge ? 1 : 0);

        return direction === 0 ? null : { node, direction };
    }

    updatePointerTarget(clientX, clientY) {
        const drag = this.pointerDrag;
        if (!drag?.active) return;

        const element = document.elementFromPoint(clientX, clientY);
        const group = element?.closest?.('[data-group-key]');
        const pool = element?.closest?.('[data-pool]');
        const target = group && this.root.contains(group)
            ? group
            : (pool && this.root.contains(pool) ? pool : null);

        if (drag.target === target) return;

        drag.target?.classList.remove('is-over');
        target?.classList.add('is-over');
        drag.target = target;
    }

    cleanupPointerDrag() {
        const drag = this.pointerDrag;
        if (!drag) return;

        window.clearTimeout(drag.holdTimer);
        drag.target?.classList.remove('is-over');
        if (drag.frame !== null) cancelAnimationFrame(drag.frame);
        drag.ghost?.remove();
        drag.card?.classList.remove('is-dragging');
        this.pointerDrag = null;
        if (drag.card?.hasPointerCapture?.(drag.pointerId)) drag.card.releasePointerCapture(drag.pointerId);
        this.root.classList.remove('is-pointer-dragging');
        this.root.classList.toggle('is-receiving', this.selectedId !== null);
        if (drag.active) this.updateGroupLabels();
    }

    selectCard(id) {
        if (this.checking) return;

        this.selectedId = this.selectedId === id ? null : id;
        this.notice = null;
        this.updateSelection();
        this.updateControls();
        if (this.selectedId !== null) this.announce(this.labels.selected);
    }

    moveCard(id, groupKey) {
        if (this.checking || !this.groups.some((group) => String(group.key) === String(groupKey))) return;

        const card = this.cardFor(id);
        const zone = [...this.nodes.groups.children]
            .find((candidate) => candidate.dataset.groupKey === String(groupKey));
        const target = zone?.querySelector('[data-group-placed]');

        if (!card || !target || this.assignments.get(id) === groupKey) return;

        this.clearResult(id, card);
        this.assignments.set(id, groupKey);
        card.classList.add('is-placed');
        card.dataset.tone = zone.dataset.tone;
        target.append(card);
        this.selectedId = null;
        this.notice = null;
        this.updateInterface();
        this.pulseCount(groupKey);
        this.announce(this.labels.moved);
    }

    returnToPool(id) {
        if (this.checking || !this.assignments.has(id)) return;

        const card = this.cardFor(id);
        if (!card) return;

        this.clearResult(id, card);
        this.assignments.delete(id);
        card.classList.remove('is-placed');
        delete card.dataset.tone;
        this.nodes.cards.append(card);
        this.selectedId = null;
        this.notice = null;
        this.updateInterface();
        this.announce(this.labels.returned);
    }

    showNotice(key) {
        this.notice = key;
        this.updateControls();
        this.announce(this.labels[key]);
    }

    pulseCount(groupKey) {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

        [...this.nodes.bar.children, ...this.nodes.groups.children]
            .filter((zone) => zone.dataset.groupKey === String(groupKey))
            .forEach((zone) => zone.querySelector('[data-group-count]')?.animate?.(
                [{ transform: 'scale(1)' }, { transform: 'scale(1.25)' }, { transform: 'scale(1)' }],
                { duration: 180, easing: 'ease-out' },
            ));
    }

    clearResult(id, card) {
        this.closeModal(false);
        if (!this.results.delete(id)) return;

        this.won = false;

        card.classList.remove('is-correct', 'is-incorrect');
        card.querySelector('.gg-card__status')?.replaceChildren();
        if (card.dataset.name) card.setAttribute('aria-label', card.dataset.name);
        else card.removeAttribute('aria-label');
    }

    async checkAnswers() {
        const solved = this.results.size === this.elements.length && [...this.results.values()].every(Boolean);
        if (this.checking || solved) return;

        if (this.assignments.size !== this.elements.length) {
            this.showNotice('assign_all');

            return;
        }

        const round = this.round;
        let response = null;
        let results;

        this.cleanupPointerDrag();
        this.checking = true;
        this.notice = null;
        this.selectedId = null;
        this.updateSelection();
        this.updateControls();

        try {
            let payload;
            ({ response, payload } = await sendWithCsrfRetry((csrf) => this.postPlacements(csrf)));
            results = payload?.data?.results;
        } catch {
            results = null;
        }

        if (round !== this.round) return;

        this.checking = false;

        if (!Array.isArray(results)) {
            this.showNotice(refusalFor(response));

            return;
        }

        this.results = new Map();
        let correctCount = 0;

        results.forEach((result) => {
            const correct = result.correct === true;
            this.results.set(Number(result.element_id), correct);
            if (correct) correctCount += 1;
        });

        const allCorrect = correctCount === this.elements.length;
        this.applyResults();
        this.updateInterface();
        this.root.querySelector('.gg-card.is-incorrect')?.scrollIntoView({ block: 'end' });
        this.beep(allCorrect ? 640 : 220);
        const summary = this.interpolate(this.labels.results_summary, {
            correct: correctCount,
            total: this.elements.length,
        });
        this.announce(allCorrect ? summary : `${summary} ${this.labels.wrong}`);

        if (allCorrect) {
            setTimeout(() => {
                const stillComplete = round === this.round
                    && this.results.size === this.elements.length
                    && [...this.results.values()].every(Boolean);
                if (stillComplete) this.openModal();
            }, 450);
        }
    }

    async postPlacements(csrf) {
        const { response, payload } = await fetchWithTimeout(this.checkUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf || (document.querySelector('meta[name="csrf-token"]')?.content ?? ''),
                'X-Requested-With': 'XMLHttpRequest',
                'X-Locale': document.documentElement.lang || '',
            },
            credentials: 'same-origin',
            body: JSON.stringify({
                placements: [...this.assignments].map(([elementId, groupKey]) => ({
                    element_id: Number(elementId),
                    group_key: String(groupKey),
                })),
                ...(this.statementDay === '' ? {} : { statement_day: this.statementDay }),
            }),
        });

        return { response, payload, csrfMismatch: isCsrfMismatch(response) };
    }

    applyResults() {
        this.root.querySelectorAll('[data-element-id]').forEach((card) => {
            const id = Number(card.dataset.elementId);
            const correct = this.results.get(id);
            const status = card.querySelector('.gg-card__status');

            card.classList.toggle('is-correct', correct === true);
            card.classList.toggle('is-incorrect', correct === false);
            if (status) {
                status.replaceChildren(this.icon(correct === true ? 'correct' : 'incorrect'));
            }
            const state = correct === true ? this.labels.correct_state : this.labels.incorrect_state;
            const label = card.dataset.label ? `${card.dataset.label}. ` : '';
            card.setAttribute('aria-label', `${label}${state}`);
        });
    }

    updateInterface() {
        this.updateSelection();
        this.updateGroupCounts();
        this.updateStats();
        this.updateControls();
        this.root.classList.toggle('is-ready', this.isReady());
        this.scheduleLayout();
    }

    isReady() {
        return this.elements.length > 0 && this.assignments.size === this.elements.length;
    }

    watchLayout() {
        if (!window.ResizeObserver) return;

        const observer = new ResizeObserver(() => this.scheduleLayout());
        [this.nodes.stage, this.nodes.bar, this.nodes.pool, this.nodes.cards, this.nodes.groups]
            .forEach((node) => observer.observe(node));
    }

    scheduleLayout() {
        if (this.layoutFrame !== null) return;

        this.layoutFrame = requestAnimationFrame(() => {
            this.layoutFrame = null;
            this.applyLayout();
        });
    }

    applyLayout() {
        const stacked = this.isStacked();
        const panels = [...this.nodes.groups.children];
        const filled = panels.filter((panel) => panel.classList.contains('has-items'));
        const lone = stacked && filled.length % 2 === 1 ? filled.at(-1) : null;

        panels.forEach((panel) => panel.classList.toggle('is-lone', panel === lone));

        const stage = stacked && overflows(this.nodes.stage);
        const pool = !stacked && overflows(this.nodes.pool);
        const groups = !stacked && overflows(this.nodes.groups);

        this.nodes.stage.toggleAttribute('data-scrolls', stage);
        this.nodes.pool.toggleAttribute('data-scrolls', pool);
        this.nodes.groups.toggleAttribute('data-scrolls', groups);
        this.nodes.stage.style.setProperty('--gg-bar-height', `${this.nodes.bar.offsetHeight}px`);

        this.root.style.removeProperty('--gg-title-height');
        if (!this.assignments.size) {
            const titles = [...this.nodes.groups.querySelectorAll('.gg-group__title')].map((title) => title.offsetHeight);
            this.root.style.setProperty('--gg-title-height', `${Math.max(0, ...titles)}px`);
            if (overflows(this.nodes.groups)) this.root.style.removeProperty('--gg-title-height');
        }
    }

    updateSelection() {
        this.root.querySelectorAll('.gg-card').forEach((card) => {
            const active = Number(card.dataset.elementId) === this.selectedId;
            card.classList.toggle('is-selected', active);
            card.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        this.updateGroupLabels();
    }

    updateGroupCounts() {
        this.root.querySelectorAll('[data-group-key]').forEach((zone) => {
            const groupKey = zone.dataset.groupKey;
            const count = [...this.assignments.values()].filter((value) => value === groupKey).length;
            const node = zone.querySelector('[data-group-count]');

            if (node) node.textContent = String(count);
            zone.classList.toggle('has-items', count > 0);
        });
        this.updateGroupLabels();
    }

    updateGroupLabels() {
        const own = this.assignments.get(this.pointerDrag?.active ? this.pointerDrag.id : this.selectedId);

        this.root.querySelectorAll('[data-group-key]').forEach((zone) => {
            const name = this.groups.find((group) => String(group.key) === zone.dataset.groupKey)?.name ?? '';
            const count = zone.querySelector('[data-group-count]')?.textContent ?? '0';
            const button = zone.matches('button') ? zone : zone.querySelector('.gg-group__target');
            const current = zone.dataset.groupKey === own;
            const offered = this.selectedId !== null && zone.dataset.groupKey !== this.assignments.get(this.selectedId);
            const action = offered ? `${this.labels.drop_here}: ` : '';

            zone.classList.toggle('is-own', current);

            button?.setAttribute('aria-label', `${action}${name} (${count})`);
        });
    }

    updateStats() {
        const assigned = this.assignments.size;
        const percentage = this.elements.length ? Math.round((assigned / this.elements.length) * 100) : 0;
        const correct = [...this.results.values()].filter(Boolean).length;
        const incorrect = [...this.results.values()].filter((value) => value === false).length;

        this.nodes.correct.textContent = String(correct);
        this.nodes.mistakes.textContent = String(incorrect);
        this.nodes.remaining.textContent = String(Math.max(0, this.elements.length - assigned));
        this.nodes.progress.textContent = `${percentage}%`;
        this.nodes.progressBar.style.width = `${percentage}%`;
    }

    updateControls() {
        const ready = this.isReady();

        this.nodes.check.setAttribute('aria-disabled', ready ? 'false' : 'true');
        if (this.checking) this.nodes.check.setAttribute('aria-busy', 'true');
        else this.nodes.check.removeAttribute('aria-busy');
        const action = this.won ? this.labels.again : this.labels.check;
        this.nodes.checkLabel.textContent = this.checking ? this.labels.checking : action;
        this.nodes.checkIcon.replaceChildren(...(this.checking ? [this.icon('checking')] : []));
        this.nodes.returnSelected.hidden = this.selectedId === null || !this.assignments.has(this.selectedId) || this.checking;
        this.root.classList.toggle('is-receiving', this.selectedId !== null && !this.checking);
        this.updateNote();
    }

    noteState() {
        if (this.checking) return { key: 'checking' };
        if (['request_failed', 'check_unavailable', 'check_stale'].includes(this.notice)) {
            return { key: this.notice, tone: 'error', icon: 'warning' };
        }
        if (this.notice) return { key: this.notice, tone: 'accent' };
        if (this.selectedId !== null) return { key: 'selected', tone: 'accent' };
        if (this.results.size === this.elements.length && [...this.results.values()].every(Boolean)) {
            return { key: 'right', tone: 'success', icon: 'correct' };
        }
        if ([...this.results.values()].includes(false)) return { key: 'wrong', tone: 'error', icon: 'incorrect' };

        return { key: this.isReady() ? 'ready_check' : 'start' };
    }

    updateNote() {
        const { key, tone = 'plain', icon = null } = this.noteState();

        this.nodes.note.dataset.tone = tone;
        this.nodes.noteIcon.replaceChildren(...(icon ? [this.icon(icon)] : []));
        this.nodes.noteText.textContent = String(this.labels[key] || '');
    }

    interpolate(template, values) {
        return Object.entries(values).reduce(
            (message, [key, value]) => String(message || '').replace(`:${key}`, String(value)),
            String(template || ''),
        );
    }

    announce(message) {
        if (this.nodes.live) this.nodes.live.textContent = String(message || '');
    }

    beep(frequency) {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext;
        if (!this.sound || !AudioContextClass) return;

        const context = new AudioContextClass();
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(0.08, context.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, context.currentTime + 0.12);
        oscillator.connect(gain).connect(context.destination);
        oscillator.start();
        oscillator.stop(context.currentTime + 0.13);
        oscillator.addEventListener('ended', () => void context.close());
    }

    openModal() {
        if (!this.nodes.modal.hidden) return;

        this.won = true;
        this.updateControls();
        this.nodes.modal.hidden = false;
        this.modalOpenedAt = performance.now();
        this.releaseModalFocus = trapDialogFocus(this.nodes.modal.querySelector('[role="dialog"]'), {
            onEscape: () => this.closeModal(),
        });
    }

    closeModal(restoreFocus = true) {
        if (!this.nodes.modal || this.nodes.modal.hidden) return;

        this.nodes.modal.hidden = true;

        if (typeof this.releaseModalFocus === 'function') {
            this.releaseModalFocus(restoreFocus);
            this.releaseModalFocus = null;
        }
    }
}

const root = document.getElementById('groupingGame');

if (root) {
    const source = root.querySelector('[data-game-payload]');
    let payload = {};

    try {
        payload = JSON.parse(source?.textContent || '{}');
    } catch (_) {
        payload = {};
    }

    new GroupingGame(root, payload).init();
}

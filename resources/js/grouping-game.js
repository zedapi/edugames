import '../css/guest-gate.css';
import '../css/grouping-game.css';
import { goHomeOrBack } from './lib/home-nav.js';
import { renderRich } from './lib/render-rich.js';
import { trapDialogFocus } from './lib/modal-focus.js';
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

// Text-only cards get one of these tones. The pick is a hash of the element id,
// never Math.random(), so a card keeps its colour through re-render, drag and
// restart. Each tone carries its own light and dark surface/ink pair in CSS.
const CARD_TONE_COUNT = 8;

const toneForElement = (id) => {
    const source = String(id ?? '');
    let hash = 5381;

    for (let index = 0; index < source.length; index += 1) {
        hash = ((hash * 33) ^ source.charCodeAt(index)) >>> 0;
    }

    return hash % CARD_TONE_COUNT;
};

const fetchWithTimeout = (url, options = {}) => {
    const controller = new AbortController();
    const timeoutId = window.setTimeout(() => controller.abort(), CHECK_TIMEOUT_MS);

    return fetch(url, {
        ...options,
        signal: options.signal ?? controller.signal,
    }).finally(() => window.clearTimeout(timeoutId));
};

class GroupingGame {
    constructor(root, payload) {
        this.root = root;
        this.groups = Array.isArray(payload.groups) ? payload.groups : [];
        this.elements = Array.isArray(payload.elements) ? payload.elements : [];
        this.labels = payload.labels || {};
        this.checkUrl = String(root.dataset.checkUrl || '');
        this.assignments = new Map();
        this.results = new Map();
        this.selectedId = null;
        this.checking = false;
        this.sound = true;
        this.round = 0;
        this.pointerDrag = null;
        this.suppressClickUntil = 0;
        this.releaseModalFocus = null;
        this.viewControlsOpen = false;
        this.viewPanelHideTimer = null;
        this.densityFrame = null;
        this.nodes = {
            groups: root.querySelector('[data-group-grid]'),
            cards: root.querySelector('[data-card-pool]'),
            progress: root.querySelector('[data-progress]'),
            progressBar: root.querySelector('[data-progress-bar]'),
            correct: root.querySelector('[data-correct]'),
            mistakes: root.querySelector('[data-mistakes]'),
            remaining: root.querySelector('[data-remaining]'),
            live: root.querySelector('[data-live]'),
            modal: root.querySelector('[data-modal]'),
            modalCorrect: root.querySelector('[data-modal-correct]'),
            modalMistakes: root.querySelector('[data-modal-mistakes]'),
            empty: root.querySelector('[data-empty]'),
            check: root.querySelector('[data-check]'),
            checkIcon: root.querySelector('[data-check-icon]'),
            checkLabel: root.querySelector('[data-check-label]'),
            checkHint: root.querySelector('[data-check-hint]'),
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
            this.root.querySelector('main')?.setAttribute('hidden', 'hidden');
            this.root.querySelector('.gg-submit-bar')?.setAttribute('hidden', 'hidden');
            this.nodes.empty.hidden = false;

            return;
        }

        this.bindControls();
        this.restart();
    }

    bindControls() {
        this.root.querySelector('[data-restart]')?.addEventListener('click', () => this.restart());
        this.root.querySelector('[data-play-again]')?.addEventListener('click', () => this.restart());
        this.nodes.check?.addEventListener('click', () => void this.checkAnswers());
        this.nodes.returnSelected?.addEventListener('click', () => {
            if (this.selectedId !== null) this.returnToPool(this.selectedId);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && this.nodes.modal && !this.nodes.modal.hidden) this.closeModal();
            else if (event.key === 'Escape' && this.viewControlsOpen) this.setViewControlsOpen(false);
        });
        window.addEventListener('resize', () => this.scheduleDensity(), { passive: true });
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
                // On <html> so the page-scope game background keeps painting.
                if (document.fullscreenElement) await document.exitFullscreen();
                else await document.documentElement.requestFullscreen();
            } catch (_) {
                this.announce(this.labels.request_failed);
            }
        });
        document.addEventListener('fullscreenchange', () => {
            const button = this.root.querySelector('[data-fullscreen]');
            const active = Boolean(document.fullscreenElement);
            const label = active ? this.labels.exit_fullscreen : this.labels.fullscreen;

            if (button) button.dataset.fullscreenState = active ? 'exit' : 'enter';
            button?.setAttribute('aria-label', label);
            button?.setAttribute('title', label);
            this.scheduleDensity();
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
        this.closeModal(false);
        this.renderGroups();
        this.renderCards(shuffle(this.elements));
        this.updateInterface();
    }

    renderGroups() {
        this.nodes.groups.replaceChildren();

        this.groups.forEach((group) => {
            const zone = document.createElement('article');
            zone.className = `gg-group gg-group--${String(group.color || 'emerald')}`;
            zone.dataset.groupKey = String(group.key || '');

            if (group.background_url) {
                zone.style.setProperty('--group-image', `url("${String(group.background_url).replace(/["\\]/g, '\\$&')}")`);
                zone.classList.add('has-image');
            }

            const header = document.createElement('div');
            header.className = 'gg-group__header';
            const icon = this.icon('group');
            const heading = document.createElement('h2');
            heading.className = 'gg-group__title';
            renderRich(heading, String(group.name || ''), { displayAuto: true });
            const count = document.createElement('span');
            count.className = 'gg-group__count';
            count.textContent = '0';
            count.dataset.groupCount = '';
            header.append(icon, heading, count);

            const target = document.createElement('button');
            target.type = 'button';
            target.className = 'gg-group__target';
            const targetLabel = document.createElement('span');
            targetLabel.textContent = String(this.labels.drop_here || '');
            target.append(this.icon('drop'), targetLabel);
            target.setAttribute('aria-label', `${this.labels.drop_here || ''}: ${String(group.name || '')}`);
            target.addEventListener('click', () => {
                if (this.selectedId !== null) this.moveCard(this.selectedId, zone.dataset.groupKey);
            });

            const placed = document.createElement('div');
            placed.className = 'gg-group__placed';
            placed.dataset.groupPlaced = '';
            zone.append(header, target, placed);
            this.nodes.groups.append(zone);
        });
    }

    renderCards(cards) {
        this.nodes.cards.replaceChildren();

        cards.forEach((element) => {
            const card = document.createElement('button');
            card.type = 'button';
            card.className = 'gg-card';
            card.dataset.elementId = String(element.id);
            card.dataset.label = String(element.text || '');
            card.setAttribute('aria-pressed', 'false');
            card.dataset.tone = String(toneForElement(element.id));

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
                    image.sizes = '7.5rem';
                }
                image.src = String(element.image_url);
                image.alt = String(element.text || '');
                image.draggable = false;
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
            this.bindPointerDrag(card, Number(element.id));
            this.nodes.cards.append(card);
        });
    }

    bindPointerDrag(card, id) {
        // A single Pointer Events pipeline handles mouse, touch and pen. The ghost
        // and drop-target lookups are throttled through requestAnimationFrame so a
        // burst of pointermove events collapses into at most one paint per frame.
        card.addEventListener('pointerdown', (event) => {
            if (!event.isPrimary || this.checking) return;
            if (event.pointerType === 'mouse' && event.button !== 0) return;

            this.cleanupPointerDrag();
            this.pointerDrag = {
                pointerId: event.pointerId,
                id,
                card,
                startX: event.clientX,
                startY: event.clientY,
                active: false,
                ghost: null,
                target: null,
                lastX: event.clientX,
                lastY: event.clientY,
                scrollDirection: 0,
                frame: null,
            };
            card.setPointerCapture?.(event.pointerId);
        });
        card.addEventListener('pointermove', (event) => {
            const drag = this.pointerDrag;
            if (!drag || drag.pointerId !== event.pointerId) return;

            drag.lastX = event.clientX;
            drag.lastY = event.clientY;

            if (!drag.active) {
                const distance = Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY);
                if (distance < 6) return;
                this.activatePointerDrag(drag);
            }

            event.preventDefault();
            this.requestDragFrame();
        });
        card.addEventListener('pointerup', (event) => {
            const drag = this.pointerDrag;
            if (!drag || drag.pointerId !== event.pointerId) return;

            if (!drag.active) {
                // A tap/click without movement: let the click handler select the card.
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
            else if (target?.matches('.gg-pool')) this.returnToPool(id);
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
        document.body.append(ghost);
        drag.active = true;
        drag.ghost = ghost;
        drag.card.classList.add('is-dragging');
        this.root.classList.add('is-pointer-dragging');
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

        const edge = Math.min(96, window.innerHeight * 0.18);
        drag.scrollDirection = lastY < edge ? -1 : (lastY > window.innerHeight - edge ? 1 : 0);

        if (drag.scrollDirection !== 0) {
            const scroller = this.nodes.stage || document.scrollingElement;
            scroller?.scrollBy({ top: drag.scrollDirection * 12, left: 0, behavior: 'auto' });
            // Keep the loop alive so auto-scroll continues even while the pointer is held still.
            drag.frame = requestAnimationFrame(() => this.runDragFrame());
        }
    }

    updatePointerTarget(clientX, clientY) {
        const drag = this.pointerDrag;
        if (!drag?.active) return;

        // The ghost has pointer-events:none, so elementFromPoint already sees through it.
        const element = document.elementFromPoint(clientX, clientY);
        const group = element?.closest?.('[data-group-key]');
        const pool = element?.closest?.('.gg-pool');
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

        drag.target?.classList.remove('is-over');
        if (drag.frame !== null) cancelAnimationFrame(drag.frame);
        drag.ghost?.remove();
        drag.card?.classList.remove('is-dragging');
        if (drag.card?.hasPointerCapture?.(drag.pointerId)) drag.card.releasePointerCapture(drag.pointerId);
        this.root.classList.remove('is-pointer-dragging');
        this.pointerDrag = null;
    }

    selectCard(id) {
        if (this.checking) return;

        this.selectedId = this.selectedId === id ? null : id;
        this.updateSelection();
        this.updateControls();
        if (this.selectedId !== null) this.announce(this.labels.selected);
    }

    moveCard(id, groupKey) {
        if (this.checking || !this.groups.some((group) => String(group.key) === String(groupKey))) return;

        const card = this.root.querySelector(`[data-element-id="${id}"]`);
        const zone = [...this.root.querySelectorAll('[data-group-key]')]
            .find((candidate) => candidate.dataset.groupKey === String(groupKey));
        const target = zone?.querySelector('[data-group-placed]');

        if (!card || !target || this.assignments.get(id) === groupKey) return;

        this.clearResults();
        this.assignments.set(id, groupKey);
        card.classList.add('is-placed');
        target.append(card);
        this.selectedId = null;
        this.updateInterface();
        this.announce(this.labels.moved);
    }

    returnToPool(id) {
        if (this.checking || !this.assignments.has(id)) return;

        const card = this.root.querySelector(`[data-element-id="${id}"]`);
        if (!card) return;

        this.clearResults();
        this.assignments.delete(id);
        card.classList.remove('is-placed');
        this.nodes.cards.append(card);
        this.selectedId = null;
        this.updateInterface();
        this.announce(this.labels.returned);
    }

    clearResults() {
        if (this.results.size === 0) return;

        this.results.clear();
        this.root.querySelectorAll('.gg-card').forEach((card) => {
            card.classList.remove('is-correct', 'is-incorrect');
            card.querySelector('.gg-card__status')?.replaceChildren();
            card.removeAttribute('aria-label');
        });
        this.closeModal(false);
    }

    async checkAnswers() {
        if (this.checking || this.assignments.size !== this.elements.length) {
            if (!this.checking) this.announce(this.labels.assign_all);

            return;
        }

        // Grading is server-side: the answer keys never reach the browser, so a
        // player cannot read the payload to learn where each element belongs.
        const round = this.round;
        let payload;

        this.checking = true;
        this.updateControls();

        try {
            const response = await fetchWithTimeout(this.checkUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Locale': document.documentElement.lang || '',
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    placements: [...this.assignments].map(([elementId, groupKey]) => ({
                        element_id: Number(elementId),
                        group_key: String(groupKey),
                    })),
                }),
            });

            if (!response.ok) throw new Error(`grouping check failed: ${response.status}`);

            payload = await response.json();
        } catch {
            this.checking = false;
            this.updateControls();
            this.announce(this.labels.request_failed);

            return;
        }

        this.checking = false;

        // A restart while the request was in flight retires these results.
        if (round !== this.round) {
            this.updateControls();

            return;
        }

        this.results = new Map();
        let correctCount = 0;

        (payload?.data?.results ?? []).forEach((result) => {
            const correct = result.correct === true;
            this.results.set(Number(result.element_id), correct);
            if (correct) correctCount += 1;
        });

        const allCorrect = correctCount === this.elements.length;
        this.applyResults();
        this.updateInterface();
        this.beep(allCorrect ? 640 : 220);
        this.announce(this.interpolate(this.labels.results_summary, {
            correct: correctCount,
            total: this.elements.length,
        }));

        if (allCorrect) {
            setTimeout(() => {
                const stillComplete = round === this.round
                    && this.results.size === this.elements.length
                    && [...this.results.values()].every(Boolean);
                if (stillComplete) this.openModal();
            }, 450);
        }
    }

    applyResults() {
        this.root.querySelectorAll('.gg-card').forEach((card) => {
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
        this.updatePoolState();
        this.scheduleDensity();
    }

    // Once every element is placed the pool has nothing left to show, so it
    // collapses instead of holding a tall empty card open above the check bar.
    updatePoolState() {
        const empty = this.assignments.size === this.elements.length && this.elements.length > 0;

        this.nodes.pool?.classList.toggle('is-complete', empty);
        this.root.classList.toggle('is-ready', empty);
    }

    scheduleDensity() {
        if (this.densityFrame !== null) return;

        this.densityFrame = requestAnimationFrame(() => {
            this.densityFrame = null;
            this.applyDensity();
        });
    }

    // One batched read per frame: every group is measured first, then written, so
    // the loop never interleaves layout reads with writes.
    applyDensity() {
        const zones = [...this.root.querySelectorAll('[data-group-key]')];
        if (zones.length === 0) return;

        const measurements = zones.map((zone) => ({
            zone,
            width: zone.clientWidth,
            count: zone.querySelectorAll('[data-group-placed] .gg-card').length,
        }));

        measurements.forEach(({ zone, width, count }) => {
            const density = count >= 24 || width < 260
                ? 'compact'
                : (count >= 12 ? 'dense' : 'roomy');

            if (zone.dataset.density !== density) zone.dataset.density = density;
        });
    }

    updateSelection() {
        this.root.querySelectorAll('.gg-card').forEach((card) => {
            const active = Number(card.dataset.elementId) === this.selectedId;
            card.classList.toggle('is-selected', active);
            card.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    updateGroupCounts() {
        this.root.querySelectorAll('[data-group-key]').forEach((zone) => {
            const groupKey = zone.dataset.groupKey;
            const count = [...this.assignments.values()].filter((value) => value === groupKey).length;
            const node = zone.querySelector('[data-group-count]');
            if (node) node.textContent = String(count);
            zone.classList.toggle('has-items', count > 0);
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
        this.nodes.modalCorrect.textContent = String(correct);
        this.nodes.modalMistakes.textContent = String(incorrect);
    }

    updateControls() {
        const ready = this.assignments.size === this.elements.length;
        // The hint is not printed on the bar, so the button carries it instead.
        const hint = String((ready ? this.labels.ready_check : this.labels.assign_all) || '');

        this.nodes.check.disabled = !ready || this.checking;
        this.nodes.check.title = hint;
        this.nodes.checkLabel.textContent = this.checking ? this.labels.checking : this.labels.check;
        this.nodes.checkHint.textContent = hint;
        this.nodes.checkIcon.replaceChildren(this.icon(this.checking ? 'checking' : 'check'));
        this.nodes.returnSelected.disabled = this.selectedId === null || !this.assignments.has(this.selectedId) || this.checking;
        this.root.querySelectorAll('.gg-group__target').forEach((target) => {
            target.disabled = this.selectedId === null || this.checking;
        });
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
        this.nodes.modal.hidden = false;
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

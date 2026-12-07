import '../css/guest-gate.css';
import '../css/match-pairs.css';
import { BOARD_FIT_DEFAULTS, isFlowRegime, measureBoardBox, resolveBoardFit, resolveZoomState } from './lib/board-fit.js';
import { renderRich } from './lib/render-rich.js';
import { goHomeOrBack } from './lib/home-nav.js';

import invalidSoundUrl from '../match-pairs/audio/blank-act.mp3';
import flipSoundUrl from '../match-pairs/audio/card_flip.mp3';
import successSoundUrl from '../match-pairs/audio/correct-word.mp3';
import hoverSoundUrl from '../match-pairs/audio/mouse-hover.mp3';
import './lib/play-record.js';

window.addEventListener('load', () => {
    document.documentElement.classList.remove('match-pairs-loading');
}, { once: true });

const SOUND_KEY = 'edugames:match-pairs:sound';
const ZOOM_KEY = 'edugames:match-pairs:zoom';
const ZOOM_MIN_PERCENT = 80;
const ZOOM_STEP_PERCENT = 10;

const defaultI18n = {
    ready_hint: 'Flip two cards and find their pair.',
    preview_running: 'Preview active',
    sound_on: 'Sound on',
    sound_off: 'Sound off',
    complete: 'Completed',
    fullscreen: 'Fullscreen',
    fullscreen_exit: 'Exit fullscreen',
    win_title: 'All pairs matched',
    win_text: 'You cleared the board. Run it again and beat your time.',
    card_hidden: 'Card :number',
    card_image: 'Image card :number',
};

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

// Font size is a function of content length, not of the viewport: a block of N
// characters fills a card of inline size W at roughly W * k / sqrt(N), so the
// coefficient below is handed to CSS in `cqi` units and clamped there. The card
// front scrolls when the floor is still not enough, so an underestimate degrades
// into a scroll rather than into clipped text.
const TEXT_FIT_COEFFICIENT = 92;
const TEXT_FIT_MIN = 3.4;
const TEXT_FIT_MAX = 22;
const CARD_RISE_STAGGER_CAP = 24;

// Past roughly this length the type has shrunk to its floor and wraps to many
// lines, where centred text is measurably harder to read than start-aligned.
const LONGFORM_LENGTH = 240;

const normalizedLength = (value) => String(value ?? '').replace(/\s+/g, ' ').trim().length;

const textFitFor = (value) => {
    const length = normalizedLength(value);

    if (length === 0) {
        return TEXT_FIT_MAX;
    }

    return clamp(TEXT_FIT_COEFFICIENT / Math.sqrt(length), TEXT_FIT_MIN, TEXT_FIT_MAX);
};

const safeStorageGet = (key) => {
    try {
        return window.localStorage.getItem(key);
    } catch (_) {
        return null;
    }
};

const safeStorageSet = (key, value) => {
    try {
        window.localStorage.setItem(key, value);
    } catch (_) {
        // Ignore storage errors.
    }
};

const shuffle = (items) => {
    const next = [...items];

    for (let index = next.length - 1; index > 0; index -= 1) {
        const swapIndex = Math.floor(Math.random() * (index + 1));
        [next[index], next[swapIndex]] = [next[swapIndex], next[index]];
    }

    return next;
};

class MatchPairsGame {
    constructor(root, config) {
        this.root = root;
        this.config = config;
        this.i18n = {
            ...defaultI18n,
            ...(config?.i18n ?? {}),
        };

        this.soundEnabled = true;
        this.zoom = 100;
        this.zoomMax = 100;
        this.zoomScalable = true;
        this.zoomPreference = 100;
        this.elapsedSeconds = 0;
        this.moves = 0;
        this.matchedPairs = 0;
        this.openCards = [];
        this.completed = false;
        this.processing = false;
        this.previewActive = false;
        this.hasInteracted = false;
        this.timer = null;
        this.previewTimer = null;
        this.resolveTimer = null;
        this.round = 0;
        this.deck = [];
        this.cardMap = new Map();
        this.viewControlsOpen = false;
        this.activeBeforeModal = null;
        this.boardLayoutFrame = null;

        this.pairs = this.normalizePairs(config?.pairs ?? []);
        this.totalPairs = this.pairs.length;
        this.elements = this.collectElements();
        this.audio = this.createAudio();
    }

    collectElements() {
        return {
            board: this.root.querySelector('#mpBoard'),
            boardShell: this.root.querySelector('.mp-board-shell'),
            shell: this.root.querySelector('.mp-shell'),
            emptyState: this.root.querySelector('#mpEmptyState'),
            status: this.root.querySelector('#mpStatus'),
            timerValue: this.root.querySelector('#mpTimerValue'),
            matchesValue: this.root.querySelector('#mpMatchesValue'),
            accuracyValue: this.root.querySelector('#mpAccuracyValue'),
            previewBtn: this.root.querySelector('#mpPreviewBtn'),
            restartBtn: this.root.querySelector('#mpRestartBtn'),
            homeBtn: this.root.querySelector('#mpHomeBtn'),
            soundBtn: this.root.querySelector('#mpSoundBtn'),
            zoomOutBtn: this.root.querySelector('#mpZoomOutBtn'),
            zoomInBtn: this.root.querySelector('#mpZoomInBtn'),
            zoomLabel: this.root.querySelector('#mpZoomLabel'),
            fullscreenBtn: this.root.querySelector('#mpFullscreenBtn'),
            viewControls: this.root.querySelector('#mpViewControls'),
            viewSettingsBtn: this.root.querySelector('#mpViewSettingsBtn'),
            viewControlsPanel: this.root.querySelector('#mpViewControlsPanel'),
            winModal: this.root.querySelector('#mpWinModal'),
            closeModalBtn: this.root.querySelector('#mpCloseModalBtn'),
            replayBtn: this.root.querySelector('#mpReplayBtn'),
            finalScore: this.root.querySelector('#mpFinalScore'),
            finalMoves: this.root.querySelector('#mpFinalMoves'),
            finalTime: this.root.querySelector('#mpFinalTime'),
            finalAccuracy: this.root.querySelector('#mpFinalAccuracy'),
            confetti: this.root.querySelector('#mpConfetti'),
        };
    }

    createAudio() {
        const define = (url, volume) => {
            const audio = new Audio(url);
            audio.preload = 'auto';
            audio.volume = volume;

            return audio;
        };

        return {
            flip: define(flipSoundUrl, 0.42),
            invalid: define(invalidSoundUrl, 0.3),
            hover: define(hoverSoundUrl, 0.18),
            success: define(successSoundUrl, 0.58),
        };
    }

    label(key, fallback) {
        const value = this.i18n[key];

        return typeof value === 'string' && value !== '' ? value : fallback;
    }

    format(key, fallback, replacements = {}) {
        return Object.entries(replacements).reduce(
            (text, [token, value]) => text.split(`:${token}`).join(String(value)),
            this.label(key, fallback),
        );
    }

    // A face-down card must not expose its content to assistive technology, or a
    // screen reader could read the whole board without flipping anything.
    updateCardName(card) {
        if (!card.element) {
            return;
        }

        const revealed = card.flipped || card.matched || card.previewing;
        card.element.setAttribute('aria-label', revealed ? card.revealedName : card.hiddenName);
    }

    normalizePairs(rawPairs) {
        if (!Array.isArray(rawPairs)) {
            return [];
        }

        return rawPairs
            .map((pair, index) => {
                const left = this.normalizeSide(pair?.left, `A${index + 1}`);
                const right = this.normalizeSide(pair?.right, `B${index + 1}`);

                if (!left || !right) {
                    return null;
                }

                return {
                    id: String(pair?.id ?? `pair-${index + 1}`),
                    left,
                    right,
                };
            })
            .filter(Boolean);
    }

    normalizeSide(side, fallbackLabel) {
        const type = String(side?.type ?? '').trim().toLowerCase() === 'image' ? 'image' : 'text';
        const value = String(side?.value ?? '').trim();
        const name = String(side?.name ?? '').trim();
        const caption = type === 'image' ? String(side?.caption ?? '').trim() : '';
        const unavailable = type === 'image' && Boolean(side?.image_unavailable);

        if (value === '' && !unavailable) {
            return null;
        }

        return {
            type,
            value,
            name,
            caption,
            unavailable,
            label: unavailable ? this.label('image_unavailable', 'Image unavailable') : (name || (type === 'text' ? value : fallbackLabel)),
        };
    }

    boot() {
        this.soundEnabled = this.resolveSoundState();
        this.zoomPreference = this.resolveZoom();

        this.bindControls();
        this.applySoundState(this.soundEnabled, false);
        this.applyZoom(this.zoom, false);
        this.renderDeck();
        this.updateStats();
        this.updateStatus(this.label('ready_hint', defaultI18n.ready_hint));
        this.updateActionState();
        this.updateFullscreenState();
        this.setViewControlsOpen(false);

        if (this.totalPairs > 0) {
            this.startTimer();
        } else {
            this.showEmptyState();
        }
    }

    resolveSoundState() {
        const saved = safeStorageGet(SOUND_KEY);

        return saved === null ? true : saved !== '0';
    }

    resolveZoom() {
        const saved = Number.parseInt(String(safeStorageGet(ZOOM_KEY) ?? ''), 10);

        if (Number.isNaN(saved)) {
            return 100;
        }

        return clamp(saved, 80, 140);
    }

    bindControls() {
        this.elements.previewBtn?.addEventListener('click', () => {
            this.hasInteracted = true;
            this.previewAll();
        });

        this.elements.restartBtn?.addEventListener('click', () => {
            this.hasInteracted = true;
            this.restart();
        });

        this.elements.homeBtn?.addEventListener('click', () => {
            goHomeOrBack(this.config.homeUrl);
        });

        this.elements.replayBtn?.addEventListener('click', () => {
            this.hasInteracted = true;
            this.closeModal();
            this.restart();
        });

        this.elements.closeModalBtn?.addEventListener('click', () => {
            this.closeModal();
        });

        this.elements.soundBtn?.addEventListener('click', () => {
            this.hasInteracted = true;
            this.toggleSound();
        });

        this.elements.zoomOutBtn?.addEventListener('click', () => {
            if (this.elements.zoomOutBtn.getAttribute('aria-disabled') === 'true') {
                return;
            }

            this.applyZoom(this.zoom - ZOOM_STEP_PERCENT);
        });

        this.elements.zoomInBtn?.addEventListener('click', () => {
            if (this.elements.zoomInBtn.getAttribute('aria-disabled') === 'true') {
                return;
            }

            this.applyZoom(this.zoom + ZOOM_STEP_PERCENT);
        });

        this.elements.fullscreenBtn?.addEventListener('click', () => {
            this.toggleFullscreen();
        });

        this.elements.viewSettingsBtn?.addEventListener('click', (event) => {
            event.stopPropagation();
            this.toggleViewControls();
        });

        this.elements.viewControlsPanel?.addEventListener('click', (event) => {
            event.stopPropagation();
        });

        document.addEventListener('fullscreenchange', () => {
            this.updateFullscreenState();
            this.scheduleBoardLayout();
        });

        window.addEventListener('resize', () => {
            this.scheduleBoardLayout();
        }, { passive: true });

        // The consent banner changes `.mp-shell`'s padding, which the board's own box
        // never reports: both elements are observed.
        if (typeof ResizeObserver === 'function') {
            this.boardObserver = new ResizeObserver(() => {
                this.scheduleBoardLayout();
            });

            [this.elements.boardShell, this.elements.shell].forEach((element) => {
                if (element) {
                    this.boardObserver.observe(element);
                }
            });
        }

        document.addEventListener('click', (event) => {
            if (!this.viewControlsOpen || !this.elements.viewControls) {
                return;
            }

            if (!this.elements.viewControls.contains(event.target)) {
                this.setViewControlsOpen(false);
            }
        });

        window.addEventListener('keydown', (event) => {
            if (event.key === 'Tab' && this.elements.winModal && !this.elements.winModal.hidden) {
                this.trapModalFocus(event);
                return;
            }

            if (event.key === 'Escape') {
                this.setViewControlsOpen(false);
                this.closeModal();
            }
        });
    }

    toggleViewControls() {
        this.setViewControlsOpen(!this.viewControlsOpen);
    }

    setViewControlsOpen(open) {
        this.viewControlsOpen = Boolean(open);

        if (this.elements.viewControls) {
            this.elements.viewControls.classList.toggle('is-open', this.viewControlsOpen);
            this.elements.viewControls.classList.toggle('is-collapsed', !this.viewControlsOpen);
        }

        if (this.elements.viewSettingsBtn) {
            this.elements.viewSettingsBtn.setAttribute('aria-expanded', this.viewControlsOpen ? 'true' : 'false');
        }

        if (this.elements.viewControlsPanel) {
            this.elements.viewControlsPanel.hidden = !this.viewControlsOpen;
            this.elements.viewControlsPanel.setAttribute('aria-hidden', this.viewControlsOpen ? 'false' : 'true');

            if ('inert' in this.elements.viewControlsPanel) {
                this.elements.viewControlsPanel.inert = !this.viewControlsOpen;
            }
        }
    }

    buildDeck() {
        const deck = this.pairs.flatMap((pair) => ([
            this.createDeckCard(pair, 'left'),
            this.createDeckCard(pair, 'right'),
        ]));

        return shuffle(deck);
    }

    createDeckCard(pair, side) {
        const entry = pair[side];

        return {
            uid: `${pair.id}:${side}`,
            pairId: pair.id,
            side,
            type: entry.type,
            value: entry.value,
            name: entry.name,
            caption: entry.caption,
            unavailable: entry.unavailable,
            label: entry.label,
            matched: false,
            flipped: false,
            previewing: false,
            element: null,
        };
    }

    renderDeck() {
        this.deck = this.buildDeck();
        this.cardMap.clear();

        if (!this.elements.board) {
            return;
        }

        if (this.deck.length === 0) {
            this.showEmptyState();
            return;
        }

        const fragment = document.createDocumentFragment();

        this.applyBoardLayout(this.deck.length);

        this.deck.forEach((card, index) => {
            const element = this.renderCard(card, index);
            card.element = element;
            this.cardMap.set(card.uid, card);
            fragment.appendChild(element);
        });

        this.elements.board.replaceChildren(fragment);
        this.elements.board.hidden = false;

        if (this.elements.emptyState) {
            this.elements.emptyState.hidden = true;
        }
    }

    applyBoardLayout(cardCount) {
        const board = this.elements.board;
        const shell = this.elements.boardShell;

        if (!board || !shell) {
            return;
        }

        const boardStyle = window.getComputedStyle(board);

        if (isFlowRegime(boardStyle)) {
            this.setBoardProperty('--mp-board-columns', '');
            this.setBoardProperty('--mp-board-max', '');
            shell.style.removeProperty('--mp-board-box-h');
            shell.toggleAttribute('data-mp-scrolls', false);
            this.applyZoomState({ maxZoomPercent: 100, scalable: false });

            return;
        }

        const box = measureBoardBox(shell, boardStyle);
        const fit = resolveBoardFit({ cardCount, minCardPx: this.resolveCardFloor(), ...box });

        this.setBoardProperty('--mp-board-columns', String(fit.columns));
        this.setBoardProperty('--mp-board-max', `${Math.round(fit.boardWidth)}px`);
        shell.style.setProperty('--mp-board-box-h', `${Math.round(box.availHeight)}px`);
        shell.toggleAttribute('data-mp-scrolls', !fit.fits);
        this.applyZoomState({ maxZoomPercent: fit.maxZoomPercent, scalable: true });
    }

    resolveCardFloor() {
        const hasText = this.deck.some((card) => card.type === 'text');

        return hasText ? BOARD_FIT_DEFAULTS.minTextCardPx : BOARD_FIT_DEFAULTS.minCardPx;
    }

    setBoardProperty(name, value) {
        const board = this.elements.board;

        if (!board || board.style.getPropertyValue(name) === value) {
            return;
        }

        board.style.setProperty(name, value);
    }

    scheduleBoardLayout() {
        if (this.boardLayoutFrame || this.deck.length === 0) {
            return;
        }

        this.boardLayoutFrame = window.requestAnimationFrame(() => {
            this.boardLayoutFrame = null;
            this.applyBoardLayout(this.deck.length);
        });
    }

    renderCard(card, index) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'mp-card';
        button.classList.add(card.type === 'image' ? 'is-image' : 'is-text');
        button.setAttribute('aria-pressed', 'false');
        button.style.setProperty('--mp-card-index', String(Math.min(index, CARD_RISE_STAGGER_CAP)));

        card.hiddenName = this.format('card_hidden', defaultI18n.card_hidden, { number: index + 1 });
        // A card whose picture cannot be served is named by what it reads, not by the file it
        // was going to show.
        card.revealedName = card.type === 'text'
            ? card.value
            : (card.unavailable
                ? this.label('image_unavailable', 'Image unavailable')
                : (card.caption || card.name || this.format('card_image', defaultI18n.card_image, { number: index + 1 })));

        button.setAttribute('aria-label', card.hiddenName);

        const inner = document.createElement('span');
        inner.className = 'mp-card__inner';

        const back = document.createElement('span');
        back.className = 'mp-card__face mp-card__face--back';
        back.setAttribute('aria-hidden', 'true');

        const badge = document.createElement('span');
        badge.className = 'mp-card__badge';

        const badgeCore = document.createElement('span');
        badgeCore.className = 'mp-card__badge-core';

        if (this.config?.cardBackIconUrl) {
            const badgeIcon = document.createElement('img');
            badgeIcon.className = 'mp-card__badge-icon';
            badgeIcon.src = this.config.cardBackIconUrl;
            badgeIcon.alt = '';
            badgeIcon.decoding = 'async';
            badgeIcon.setAttribute('aria-hidden', 'true');
            badgeCore.appendChild(badgeIcon);
        } else {
            badgeCore.textContent = '?';
        }

        badge.appendChild(badgeCore);

        const front = document.createElement('span');
        front.className = 'mp-card__face mp-card__face--front';

        const frontBody = document.createElement('span');
        frontBody.className = 'mp-card__front-body';

        if (card.type === 'image' && card.unavailable) {
            const note = document.createElement('span');
            note.className = 'mp-card__image-unavailable';
            note.textContent = this.label('image_unavailable', 'Image unavailable');
            frontBody.appendChild(note);
        } else if (card.type === 'image') {
            const media = document.createElement('span');
            media.className = 'mp-card__media';

            const image = document.createElement('img');
            image.className = 'mp-card__image';
            image.src = card.value;
            image.alt = '';
            image.loading = 'lazy';
            media.appendChild(image);
            frontBody.appendChild(media);

            if (card.caption) {
                const caption = document.createElement('span');
                caption.className = 'mp-card__caption';
                renderRich(caption, card.caption, { displayAuto: false });
                frontBody.appendChild(caption);
            }
        } else {
            const text = document.createElement('span');
            text.className = 'mp-card__text';
            text.style.setProperty('--mp-text-fit', textFitFor(card.value).toFixed(2));

            if (normalizedLength(card.value) >= LONGFORM_LENGTH) {
                button.classList.add('is-longform');
            }

            renderRich(text, card.value, { displayAuto: true });
            frontBody.appendChild(text);
        }

        back.appendChild(badge);
        front.appendChild(frontBody);
        inner.append(back, front);
        button.appendChild(inner);

        button.addEventListener('click', () => {
            this.handleCardClick(card);
        });

        button.addEventListener('mouseenter', () => {
            if (!card.matched && !this.previewActive) {
                this.playSound('hover', true);
            }
        });

        return button;
    }

    handleCardClick(card) {
        this.hasInteracted = true;

        if (
            this.previewActive
            || this.processing
            || this.completed
            || card.matched
            || card.flipped
            || card.previewing
            || this.openCards.length >= 2
        ) {
            this.playSound('invalid');
            return;
        }

        this.flipCard(card);
        this.openCards.push(card);

        if (this.openCards.length === 2) {
            this.moves += 1;
            this.processing = true;
            this.updateStats();
            const round = this.round;
            this.resolveTimer = window.setTimeout(() => {
                this.resolveTimer = null;

                if (round !== this.round) {
                    return;
                }

                this.resolveOpenCards(round);
            }, 360);
        }
    }

    flipCard(card, playAudio = true) {
        card.flipped = true;
        card.element?.classList.add('is-flipped');
        card.element?.setAttribute('aria-pressed', 'true');
        this.updateCardName(card);

        if (playAudio) {
            this.playSound('flip');
        }
    }

    hideCard(card) {
        card.flipped = false;
        card.element?.classList.remove('is-mismatch');
        card.element?.classList.remove('is-flipped');
        card.element?.setAttribute('aria-pressed', 'false');
        this.updateCardName(card);

        const body = card.element?.querySelector('.mp-card__front-body');

        if (body) {
            body.scrollTop = 0;
        }
    }

    resolveOpenCards(round = this.round) {
        const [first, second] = this.openCards;

        if (!first || !second) {
            this.processing = false;
            return;
        }

        const isMatch = first.pairId === second.pairId && first.side !== second.side;

        if (isMatch) {
            this.resolveTimer = window.setTimeout(() => {
                this.resolveTimer = null;

                if (round !== this.round) {
                    return;
                }

                first.matched = true;
                second.matched = true;
                first.element?.classList.add('is-matched');
                second.element?.classList.add('is-matched');
                first.element?.setAttribute('aria-pressed', 'true');
                second.element?.setAttribute('aria-pressed', 'true');
                this.updateCardName(first);
                this.updateCardName(second);
                this.matchedPairs += 1;
                this.openCards = [];
                this.processing = false;
                this.playSound('success');
                this.updateStats();
                this.updateStatus(`${this.matchedPairs}/${this.totalPairs} ${this.label('complete', defaultI18n.complete)}`);
                this.updateActionState();

                if (this.matchedPairs === this.totalPairs) {
                    this.handleWin();
                }
            }, 360);

            return;
        }

        first.element?.classList.add('is-mismatch');
        second.element?.classList.add('is-mismatch');

        this.resolveTimer = window.setTimeout(() => {
            this.resolveTimer = null;

            if (round !== this.round) {
                return;
            }

            this.hideCard(first);
            this.hideCard(second);
            this.openCards = [];
            this.processing = false;
            this.updateStatus(this.label('ready_hint', defaultI18n.ready_hint));
            this.updateActionState();
        }, 760);
    }

    previewAll() {
        if (this.totalPairs === 0 || this.previewActive || this.processing || this.openCards.length > 0) {
            this.playSound('invalid');
            return;
        }

        this.previewActive = true;
        this.updateActionState();
        this.updateStatus(this.label('preview_running', defaultI18n.preview_running));

        this.deck.forEach((card) => {
            if (!card.matched) {
                card.previewing = true;
                card.element?.classList.add('is-preview');
                this.updateCardName(card);
            }
        });

        window.clearTimeout(this.previewTimer);
        this.previewTimer = window.setTimeout(() => {
            this.deck.forEach((card) => {
                card.previewing = false;
                card.element?.classList.remove('is-preview');
                this.updateCardName(card);
            });

            this.previewActive = false;
            this.updateActionState();
            this.updateStatus(this.label('ready_hint', defaultI18n.ready_hint));
        }, 2200);
    }

    restart() {
        this.closeModal();
        this.setViewControlsOpen(false);
        window.clearInterval(this.timer);
        window.clearTimeout(this.previewTimer);
        window.clearTimeout(this.resolveTimer);
        this.previewTimer = null;
        this.resolveTimer = null;
        this.round += 1;
        this.elapsedSeconds = 0;
        this.moves = 0;
        this.matchedPairs = 0;
        this.openCards = [];
        this.completed = false;
        this.processing = false;
        this.previewActive = false;
        this.deck = [];
        this.renderDeck();
        this.updateStats();
        this.updateStatus(this.label('ready_hint', defaultI18n.ready_hint));
        this.updateActionState();

        if (this.totalPairs > 0) {
            this.startTimer();
        } else {
            this.showEmptyState();
        }
    }

    startTimer() {
        window.clearInterval(this.timer);
        this.timer = window.setInterval(() => {
            if (this.completed) {
                return;
            }

            this.elapsedSeconds += 1;
            this.updateStats();
        }, 1000);
    }

    currentScore() {
        const raw = (this.matchedPairs * 120) - (Math.max(this.moves - this.matchedPairs, 0) * 12) - (this.elapsedSeconds * 2);

        return Math.max(0, raw);
    }

    currentAccuracy() {
        if (this.moves === 0) {
            return 100;
        }

        return Math.round((this.matchedPairs / this.moves) * 100);
    }

    updateStats() {
        const matchesLabel = `${this.matchedPairs} / ${this.totalPairs}`;

        if (this.elements.timerValue) {
            this.elements.timerValue.textContent = this.formatTime(this.elapsedSeconds);
        }

        if (this.elements.matchesValue) {
            this.elements.matchesValue.textContent = matchesLabel;
        }

        if (this.elements.accuracyValue) {
            this.elements.accuracyValue.textContent = `${this.currentAccuracy()}%`;
        }

    }

    updateStatus(text) {
        if (this.elements.status) {
            this.elements.status.textContent = typeof text === 'string' ? text : '';
        }
    }

    updateActionState() {
        const disablePreview = this.totalPairs === 0 || this.previewActive || this.processing || this.completed;

        if (this.elements.previewBtn) {
            this.elements.previewBtn.disabled = disablePreview;
        }

        if (this.elements.restartBtn) {
            this.elements.restartBtn.disabled = this.totalPairs === 0;
        }
    }

    formatTime(seconds) {
        const minutes = Math.floor(seconds / 60);
        const remainder = seconds % 60;

        return `${String(minutes).padStart(2, '0')}:${String(remainder).padStart(2, '0')}`;
    }

    applySoundState(enabled, persist = true) {
        this.soundEnabled = Boolean(enabled);

        if (persist) {
            safeStorageSet(SOUND_KEY, this.soundEnabled ? '1' : '0');
        }

        if (this.elements.soundBtn) {
            this.elements.soundBtn.dataset.soundState = this.soundEnabled ? 'on' : 'off';
            this.elements.soundBtn.classList.toggle('is-active', !this.soundEnabled);
            this.elements.soundBtn.setAttribute('aria-pressed', this.soundEnabled ? 'true' : 'false');
            this.elements.soundBtn.setAttribute('title', this.soundEnabled
                ? this.label('sound_on', defaultI18n.sound_on)
                : this.label('sound_off', defaultI18n.sound_off));
        }
    }

    toggleSound() {
        this.applySoundState(!this.soundEnabled);
    }

    applyZoom(value, persist = true) {
        this.zoomPreference = Number.isFinite(value) ? value : this.zoomPreference;
        this.applyZoomState({ maxZoomPercent: this.zoomMax, scalable: this.zoomScalable, persist });
    }

    applyZoomState({ maxZoomPercent, scalable, persist = false }) {
        const state = resolveZoomState({
            preference: this.zoomPreference,
            maxZoomPercent,
            scalable,
        });

        this.zoomMax = state.ceiling;
        this.zoomScalable = scalable;
        this.zoom = state.zoom;
        this.root.style.setProperty('--mp-card-scale', String(this.zoom / 100));

        if (persist && scalable) {
            safeStorageSet(ZOOM_KEY, String(this.zoom));
        }

        if (this.elements.zoomLabel) {
            this.elements.zoomLabel.textContent = `${this.zoom}%`;
        }

        this.markZoomControl(this.elements.zoomInBtn, state.canZoomIn);
        this.markZoomControl(this.elements.zoomOutBtn, state.canZoomOut);
    }

    // `aria-disabled`, not `disabled`: a button that disables itself under the reader's
    // own finger hands focus back to the document.
    markZoomControl(button, available) {
        if (!button) {
            return;
        }

        button.setAttribute('aria-disabled', available ? 'false' : 'true');
    }

    async toggleFullscreen() {
        if (document.fullscreenElement) {
            await document.exitFullscreen().catch(() => {});
            return;
        }

        // The chosen game background is painted on <html>; requesting fullscreen
        // on a descendant drops it and leaves the browser's black canvas.
        const target = document.documentElement;

        if (typeof target.requestFullscreen === 'function') {
            await target.requestFullscreen().catch(() => {});
        }
    }

    updateFullscreenState() {
        if (!this.elements.fullscreenBtn) {
            return;
        }

        const active = Boolean(document.fullscreenElement);
        const label = active
            ? this.label('fullscreen_exit', defaultI18n.fullscreen_exit)
            : this.label('fullscreen', defaultI18n.fullscreen);

        this.elements.fullscreenBtn.dataset.fullscreenState = active ? 'exit' : 'enter';
        this.elements.fullscreenBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
        this.elements.fullscreenBtn.setAttribute('aria-label', label);
        this.elements.fullscreenBtn.setAttribute('title', label);
    }

    playSound(name, isHover = false) {
        // Browsers reject audio before the first gesture, so nothing plays until
        // the player has actually touched the board.
        if (!this.soundEnabled || !this.hasInteracted) {
            return;
        }

        const audio = this.audio[name];

        if (!audio) {
            return;
        }

        if (isHover && !audio.paused) {
            return;
        }

        try {
            audio.currentTime = 0;
            audio.play().catch(() => {});
        } catch (_) {
            // Ignore audio playback errors.
        }
    }

    handleWin() {
        this.completed = true;
        window.clearInterval(this.timer);
        this.updateStats();
        this.updateStatus(this.label('win_title', defaultI18n.win_title));
        this.populateModalStats();
        this.renderConfetti();
        this.openModal();
        this.updateActionState();
    }

    populateModalStats() {
        const accuracy = this.currentAccuracy();

        if (this.elements.finalScore) {
            this.elements.finalScore.textContent = String(this.currentScore());
        }

        if (this.elements.finalMoves) {
            this.elements.finalMoves.textContent = String(this.moves);
        }

        if (this.elements.finalTime) {
            this.elements.finalTime.textContent = this.formatTime(this.elapsedSeconds);
        }

        if (this.elements.finalAccuracy) {
            this.elements.finalAccuracy.textContent = `${accuracy}%`;
        }
    }

    renderConfetti() {
        if (!this.elements.confetti) {
            return;
        }

        const colors = ['#0f8b8d', '#f2a154', '#1f9d6b', '#17313a', '#6fe3c3', '#ffbc72', '#ffffff', '#8fdfff'];
        const fragment = document.createDocumentFragment();

        for (let index = 0; index < 84; index += 1) {
            const item = document.createElement('span');
            item.style.setProperty('--x', String(Math.floor(Math.random() * 100)));
            item.style.setProperty('--drift', `${(Math.random() * 36) - 18}rem`);
            item.style.setProperty('--delay', `${Math.floor(Math.random() * 520)}ms`);
            item.style.setProperty('--duration', `${2200 + Math.floor(Math.random() * 2000)}ms`);
            item.style.setProperty('--color', colors[index % colors.length]);
            item.style.setProperty('--size', `${0.4 + (Math.random() * 0.7)}rem`);
            item.style.setProperty('--rotation', `${220 + Math.floor(Math.random() * 340)}deg`);
            item.style.setProperty('--round', `${Math.floor(Math.random() * 45)}%`);
            fragment.appendChild(item);
        }

        this.elements.confetti.replaceChildren(fragment);
    }

    openModal() {
        if (!this.elements.winModal) {
            return;
        }

        this.activeBeforeModal = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        this.setViewControlsOpen(false);
        document.documentElement.classList.add('mp-modal-open');
        document.body.classList.add('mp-modal-open');
        this.elements.winModal.hidden = false;
        window.requestAnimationFrame(() => {
            this.elements.closeModalBtn?.focus();
        });
    }

    trapModalFocus(event) {
        const dialog = this.elements.winModal?.querySelector('.mp-modal__dialog');

        if (!(dialog instanceof HTMLElement)) {
            return;
        }

        const focusable = Array.from(dialog.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        )).filter((element) => element instanceof HTMLElement && !element.closest('[hidden], [inert]'));

        if (focusable.length === 0) {
            event.preventDefault();
            dialog.focus({ preventScroll: true });
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        const active = document.activeElement;

        if (event.shiftKey && (active === first || !dialog.contains(active))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (active === last || !dialog.contains(active))) {
            event.preventDefault();
            first.focus();
        }
    }

    closeModal() {
        if (!this.elements.winModal || this.elements.winModal.hidden) {
            return;
        }

        this.elements.winModal.hidden = true;
        document.documentElement.classList.remove('mp-modal-open');
        document.body.classList.remove('mp-modal-open');
        this.elements.confetti?.replaceChildren();

        if (this.activeBeforeModal instanceof HTMLElement) {
            this.activeBeforeModal.focus();
        }

        this.activeBeforeModal = null;
    }

    showEmptyState() {
        if (this.elements.emptyState) {
            this.elements.emptyState.hidden = false;
        }

        if (this.elements.board) {
            this.elements.board.hidden = true;
            this.elements.board.replaceChildren();
        }

        this.updateStatus(this.label('empty_title', 'No playable pairs'));
    }
}

const root = document.getElementById('matchPairsApp');

if (root) {
    const game = new MatchPairsGame(root, window.__MATCH_PAIRS__ ?? {});
    game.boot();
}

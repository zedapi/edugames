import { initFreeGamePage } from '../shared/page-ui';
import { initViewControls } from '../shared/view-controls';
import { normalizePlayerName, readSharedPlayerName as readStoredPlayerName, persistSharedPlayerName as persistPlayerName } from '../shared/player-name';
import { createRoundProgressReporter } from '../shared/round-progress';
import { createPlayTokenStore, usernameRefusal } from '../shared/play-token';
import { sendFreeGameRequest } from '../shared/round-request';
import { playClip } from '../shared/sound';
import { getGridSize, rand, buildColors, MAX_LEVEL } from './core';
import { initMultiplayerSettings } from './multiplayer-settings';
import { startMultiplayerSession } from './multiplayer';
import { armGuestGate, flushGuestGate, gateRefusalError, gateRefusedRound } from '../shared/guest-gate-rail.js';
import * as homeCardRound from '../../js/lib/home-cards-play.js';

(() => {
    'use strict';

const FREE_GAME_CONFIG = window.__FREE_GAME_CONFIG__ || {};

let level = 1;
let score = 0;
let canClick = false;
let mpSettings = null;
let mpSession = null;
let mpLastSelection = null;
let mpStarting = false;
let mpStopUi = null;
let mpResultUi = null;
let roundTimer = null;
let timeLeft = 20;
let gameStartAt = 0;
let lastDuration = 0;
let oddTile = null;
let gameOver = false;
let resultModalTimeout = 0;
let gameRunId = 0;
let tileStateMap = new WeakMap();
let integrityActive = false;
let integrityFrameId = 0;
let integrityTimerId = 0;
let integrityNextCheck = 0;
let integrityViolations = 0;
let integrityLastHit = 0;
let integritySuspended = false;
let integrityObserver = null;
let integritySignature = '';
let expectedTileCount = 0;
let integrityCheckInterval = 0;
let integrityGraceUntil = 0;
const INTEGRITY_MIN_MS = 90;
const INTEGRITY_MAX_MS = 190;
const INTEGRITY_MUTATION_COOLDOWN = 160;
const INTEGRITY_GRACE_MS = 400;
let integrityLastMutation = 0;
let nextAnswerAllowedAt = 0;
const BASE_MIN_ANSWER_MS = 500;
const LEVEL_MIN_ANSWER_STEP_MS = 10;
const MAX_MIN_ANSWER_MS = 850;

const STORAGE_KEY = 'edugames:free-games:colors:high-score';
const START_TIME = 20;
const MAX_TIME = 20;
const LEADERBOARD_ENDPOINT = typeof LEADERBOARD_API !== 'undefined' && LEADERBOARD_API ? LEADERBOARD_API : String(FREE_GAME_CONFIG.leaderboardUrl || '');
const ROUND_ENDPOINT = String(FREE_GAME_CONFIG.roundUrl || '');
const INITIAL_LEADERBOARD = FREE_GAME_CONFIG.initialLeaderboard && typeof FREE_GAME_CONFIG.initialLeaderboard === 'object'
    ? FREE_GAME_CONFIG.initialLeaderboard
    : null;
const CURRENT_USER_NAME = typeof CURRENT_USER !== 'undefined' ? CURRENT_USER : '';
const CSRF_VALUE = typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '';
const roundProgress = createRoundProgressReporter({
    endpoint: String(FREE_GAME_CONFIG.progressUrl || ''),
    csrfToken: () => playTokens.csrf,
});
const TEXT = Object.freeze({
    namePlaceholder: 'Enter your name',
    nameHint: 'Enter your name for the leaderboard.',
    nameForbidden: 'This name contains blocked words. Please choose another one.',
    leaderboardLoading: 'Loading...',
    leaderboardFailed: 'Could not load the leaderboard.',
    leaderboardAnonymous: 'Anonymous',
    leaderboardLevel: 'Level :level',
    newRecord: 'You set a new record!',
    devtoolsPaused: 'Developer tools detected. Game paused.',
    tamperStatus: 'External interference with the game was detected.',
    statusFind: 'Find the different color',
    timeoutTitle: 'Time is up!',
    timeoutMessage: 'Decide faster. You can do better next time.',
    wrongTitle: 'Wrong color!',
    wrongMessage: 'Stay focused and try to spot the different shade.',
    tamperTitle: 'Game interference!',
    tamperMessage: 'External code interference was detected. The game was stopped.',
    victoryTitle: 'Excellent!',
    victoryMessage: 'You completed all levels successfully!',
    roundBlocked: 'Secure game start failed. Please reload and try again.',
    ...(FREE_GAME_CONFIG.i18n || {})
});
const playTokens = createPlayTokenStore({
    endpoint: String(FREE_GAME_CONFIG.playTokenUrl || ''),
    csrfToken: CSRF_VALUE,
    initial: typeof COLORS_PLAY_TOKEN !== 'undefined' ? COLORS_PLAY_TOKEN : '',
});
let colorsRoundToken = '';
let devtoolsDetected = false;
let submitLocked = false;
let submitInFlight = false;
const serverRefusedNames = new Map();
let resultRoundOnScreen = '';
let roundStartInFlight = false;
let pendingAutoStart = false;
let pendingResultSubmit = null;
let serverBest = null;
const BAD_WORDS_ENDPOINT = String(FREE_GAME_CONFIG.badWordsUrl || '/api/free-games/bad-words');
const ASSET_BASE = String(FREE_GAME_CONFIG.assetBase || '');
let badWordsList = null;
let badWordsLoading = null;
let playerNameValue = '';
const soundPath = (file) => ASSET_BASE ? `${ASSET_BASE}/sound/${file}` : `sound/${file}`;

const sounds = {
    intro: new Audio(soundPath('intro.mp3')),
    correct: new Audio(soundPath('puntos.mp3')),
    wrong: new Audio(soundPath('fallo.mp3')),
    gameOver: new Audio(soundPath('game_over.mp3'))
};

const board = document.getElementById('color-board');
const timerDisplay = document.getElementById('timer-display');
const timerBar = document.getElementById('timer-bar');
const timerSection = document.querySelector('.timer-section');
const readyBtn = document.getElementById('ready-btn');
const statusText = document.getElementById('status-text');
const startNotice = document.getElementById('start-notice');
const gamePlay = document.getElementById('game-play');
const modal = document.getElementById('modal');
const modalCard = modal?.querySelector('.modal-card');
const resultIcon = document.getElementById('result-icon');
const highScoreDisplay = document.getElementById('high-score-val');
const identityCard = document.getElementById('identity-card');
const playerDisplayName = document.getElementById('player-display-name');
const editNameBtn = document.getElementById('edit-name-btn');
const nameInput = document.getElementById('player-name');
const playerNameHint = document.getElementById('player-name-hint');
const nameModal = document.getElementById('name-modal');
const nameSaveBtn = document.getElementById('name-modal-save-btn');
const restartInlineBtn = document.getElementById('restart-inline-btn');
const resultRestartBtn = document.getElementById('result-restart-btn');
const nameModalCloseButtons = Array.from(document.querySelectorAll('[data-name-modal-close]'));
let pageUi = null;
let nameModalUi = null;

function tr(key, fallback = '') {
    return String(TEXT[key] ?? fallback);
}

function formatText(template, values = {}) {
    return Object.entries(values).reduce(
        (result, [key, value]) => result.replaceAll(`:${key}`, String(value)),
        String(template || ''),
    );
}

function iconNode(name) {
    const template = document.querySelector(`[data-icon-template="${name}"]`);
    const source = template?.content?.firstElementChild;
    return source ? source.cloneNode(true) : null;
}

const gameContainer = document.querySelector('.game-container');
const appRoot = document.querySelector('.free-game-app');

function setRestartBusy(busy) {
    [resultRestartBtn, restartInlineBtn].forEach((button) => {
        if (!button) return;
        button.disabled = busy;
        if (busy) {
            button.setAttribute('aria-busy', 'true');
        } else {
            button.removeAttribute('aria-busy');
        }
    });
}

function setRestartButtonVisible(visible) {
    if (!restartInlineBtn) return;
    restartInlineBtn.classList.toggle('hidden', !visible);
}

function setBoardPhase(phase) {
    if (!board) return;
    board.dataset.phase = phase || 'idle';
}

function clearPendingFlow() {
    if (resultModalTimeout) {
        clearTimeout(resultModalTimeout);
        resultModalTimeout = 0;
    }
    const submitPendingResult = pendingResultSubmit;
    pendingResultSubmit = null;
    submitPendingResult?.();
}

function resultIconName(finalReason, percent) {
    if (finalReason === 'tamper') {
        return 'result-retry';
    }
    if (!Number.isFinite(percent)) {
        return 'result-neutral';
    }
    if (finalReason === 'wrong' || finalReason === 'timeout') {
        return percent >= 50 ? 'result-map' : 'result-retry';
    }
    if (percent >= 90) {
        return 'result-trophy';
    }
    if (percent >= 70) {
        return 'result-medal';
    }
    if (percent >= 50) {
        return 'result-map';
    }
    return 'result-retry';
}

const TILE_ALLOWED_CLASSES = new Set(['color-tile', 'correct', 'wrong', 'reveal', 'is-hidden-preview']);
const TILE_INLINE_RESET_PROPS = [
    'background',
    'background-color',
    'background-image',
    'filter',
    'outline',
    'outline-color',
    'outline-style',
    'outline-width',
    'box-shadow',
    'transform'
];

function normalizeRgb(value) {
    return String(value || '')
        .replace(/\s+/g, '')
        .toLowerCase();
}

function computeIntegritySignature() {
    try {
        return [
            String(buildBoard),
            String(checkBoardIntegrity),
            String(showResult)
        ].join('|');
    } catch (e) {
        return '';
    }
}

function getMinAnswerIntervalMs() {
    const step = Math.min(250, Math.max(0, (level - 1) * LEVEL_MIN_ANSWER_STEP_MS));
    return Math.min(MAX_MIN_ANSWER_MS, BASE_MIN_ANSWER_MS + step);
}

function minDurationForScore(levelValue, scoreValue) {
    const correct = Math.max(0, Math.floor(scoreValue / 10));
    if (correct <= 0) return 0;
    const levelFactor = Math.min(0.3, Math.max(0, (levelValue - 1) * 0.01));
    const minSecPerCorrect = 0.5 + levelFactor;
    return Math.ceil(correct * minSecPerCorrect);
}

function isScoreMismatch(levelValue, scoreValue) {
    if (scoreValue < 0 || scoreValue % 10 !== 0) return true;
    const correct = Math.max(0, Math.floor(scoreValue / 10));
    return correct < Math.max(0, levelValue - 1) || correct > levelValue;
}

function sanitizeTileClasses(tile) {
    if (!tile) return false;
    let changed = false;
    tile.classList.forEach((cls) => {
        if (!TILE_ALLOWED_CLASSES.has(cls)) {
            tile.classList.remove(cls);
            changed = true;
        }
    });
    if (!tile.classList.contains('color-tile')) {
        tile.classList.add('color-tile');
        changed = true;
    }
    return changed;
}

function stripInlineOverrides(tile) {
    if (!tile) return false;
    let changed = false;
    TILE_INLINE_RESET_PROPS.forEach((prop) => {
        if (tile.style.getPropertyValue(prop)) {
            tile.style.removeProperty(prop);
            changed = true;
        }
    });
    return changed;
}

function recordTileState(tile, color, isOdd) {
    if (!tile) return;
    tileStateMap.set(tile, { color, isOdd: Boolean(isOdd) });
}

function syncTileState(tile, state) {
    if (!tile || !state) return false;
    let changed = false;
    if (tile.hasAttribute('data-odd')) {
        tile.removeAttribute('data-odd');
        changed = true;
    }
    if (sanitizeTileClasses(tile)) {
        changed = true;
    }
    if (stripInlineOverrides(tile)) {
        changed = true;
    }
    if (tile.style.getPropertyValue('--tile-color') !== state.color) {
        tile.style.setProperty('--tile-color', state.color, 'important');
        changed = true;
    }
    return changed;
}

function checkBoardIntegrity() {
    if (!board || integritySuspended || gameOver) return false;
    if (integrityGraceUntil && performance.now() < integrityGraceUntil) {
        return false;
    }
    let tampered = false;
    if (!(tileStateMap instanceof WeakMap)) {
        tileStateMap = new WeakMap();
        tampered = true;
    }
    const tiles = board.querySelectorAll('.color-tile');
    if (expectedTileCount && tiles.length !== expectedTileCount) {
        tampered = true;
    }
    tiles.forEach((tile) => {
        const state = tileStateMap.get(tile);
        if (!state) {
            tampered = true;
            return;
        }
        const computed = normalizeRgb(getComputedStyle(tile).backgroundColor);
        if (computed && normalizeRgb(state.color) !== computed) {
            tampered = true;
        }
        if (syncTileState(tile, state)) {
            tampered = true;
        }
    });
    if (tampered) registerIntegrityViolation();
    return tampered;
}

function registerIntegrityViolation() {
    const now = performance.now();
    if (now - integrityLastHit > 2000) {
        integrityViolations = 0;
    }
    if (now - integrityLastHit < 200) return;
    integrityLastHit = now;
    integrityViolations += 1;
    if (integrityViolations >= 4) {
        triggerTamperLock();
    }
}

function triggerTamperLock() {
    if (gameOver) return;
    if (statusText) {
        statusText.innerText = tr('tamperStatus', 'External interference with the game was detected.');
    }
    showResult('tamper', { revealOdd: true, delayMs: 0 });
}

function startIntegrityWatcher() {
    if (integrityActive) return;
    integrityActive = true;
    integritySignature = computeIntegritySignature();
    scheduleIntegrityCheck();
    setupIntegrityObserver();
    const tick = (ts) => {
        if (!integrityActive) return;
        if (ts - integrityNextCheck >= 120) {
            integrityNextCheck = ts;
            checkBoardIntegrity();
        }
        integrityFrameId = requestAnimationFrame(tick);
    };
    integrityFrameId = requestAnimationFrame(tick);
}

function stopIntegrityWatcher() {
    integrityActive = false;
    if (integrityFrameId) cancelAnimationFrame(integrityFrameId);
    integrityFrameId = 0;
    if (integrityTimerId) clearTimeout(integrityTimerId);
    integrityTimerId = 0;
    if (integrityObserver) integrityObserver.disconnect();
    integrityObserver = null;
}

function scheduleIntegrityCheck() {
    if (!integrityActive) return;
    if (integrityTimerId) clearTimeout(integrityTimerId);
    const nextDelay = INTEGRITY_MIN_MS + Math.random() * (INTEGRITY_MAX_MS - INTEGRITY_MIN_MS);
    integrityTimerId = setTimeout(() => {
        if (!integrityActive) return;
        if (integritySignature && integritySignature !== computeIntegritySignature()) {
            registerIntegrityViolation();
        }
        checkBoardIntegrity();
        scheduleIntegrityCheck();
    }, nextDelay);
}

function setupIntegrityObserver() {
    if (!board || integrityObserver) return;
    integrityObserver = new MutationObserver(() => {
        const now = performance.now();
        if (now - integrityLastMutation < INTEGRITY_MUTATION_COOLDOWN) return;
        integrityLastMutation = now;
        checkBoardIntegrity();
    });
    integrityObserver.observe(board, {
        attributes: true,
        childList: true,
        subtree: true,
        attributeFilter: ['style', 'data-odd', 'class']
    });
}

function generateResultToken() {
    try {
        if (window.crypto && window.crypto.getRandomValues) {
            const bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            return Array.from(bytes)
                .map((b) => b.toString(16).padStart(2, '0'))
                .join('');
        }
    } catch (e) {}

    const fallback = `${Date.now().toString(16)}${Math.random().toString(16).slice(2)}${Math.random().toString(16).slice(2)}`;
    return fallback.slice(0, 64);
}

async function startServerRound(levelValue = 1) {
    if (!ROUND_ENDPOINT) {
        return true;
    }

    const { response, data } = await sendFreeGameRequest({
        url: ROUND_ENDPOINT,
        playTokens,
        fields: () => ({
            level: Number(levelValue || 1),
            ...(CURRENT_USER_NAME ? {} : { username: getPlayerName() }),
        }),
    });

    if (gateRefusedRound(response, data)) {
        throw gateRefusalError();
    }

    if (!response?.ok || !data?.ok || !data?.round_token) {
        const error = new Error(String(tr('roundBlocked', 'Secure game start failed. Please reload and try again.')));
        error.nameRefused = usernameRefusal(response?.status, data);
        throw error;
    }

    colorsRoundToken = String(data.round_token || '');
    armGuestGate(data);
    roundProgress.reset();

    return true;
}

function playSound(audio) {
    if (!audio) return false;
    try {
        audio.pause();
        audio.currentTime = 0;
        const res = audio.play();
        if (res && typeof res.catch === 'function') {
            res.catch(() => {});
        }
        return true;
    } catch (e) {
        return false;
    }
}

function playWrongSequence() {
    const wrongSound = sounds.wrong;
    const overSound = sounds.gameOver;
    if (!wrongSound) {
        playSound(overSound);
        return;
    }
    let played = false;
    const playOver = () => {
        if (played) return;
        played = true;
        playSound(overSound);
    };
    wrongSound.addEventListener('ended', playOver, {
        once: true
    });
    const started = playSound(wrongSound);
    if (!started) {
        playOver();
        return;
    }
    setTimeout(playOver, 1800);
}

function normalizeForFilter(value) {
    const raw = String(value || '').toLowerCase();
    const spaced = raw.replace(/[^\p{L}\p{N}]+/gu, ' ').replace(/\s+/g, ' ').trim();
    if (!spaced) {
        return {
            spaced: '',
            compact: '',
            tokens: []
        };
    }
    return {
        spaced,
        compact: spaced.replace(/ /g, ''),
        tokens: spaced.split(' ')
    };
}

function extractBadWords(payload) {
    if (!Array.isArray(payload)) return [];
    return payload
        .map((item) => {
            if (item && typeof item === 'object') return String(item.word || '');
            return String(item || '');
        })
        .map((word) => word.trim())
        .filter((word) => word !== '');
}

function loadBadWords() {
    if (Array.isArray(badWordsList)) {
        return Promise.resolve(badWordsList);
    }
    if (badWordsLoading) {
        return badWordsLoading;
    }
    badWordsLoading = fetch(BAD_WORDS_ENDPOINT, {
        cache: 'no-store',
        credentials: 'same-origin'
    })
        .then((res) => res.ok ? res.json() : null)
        .then((data) => {
            badWordsList = extractBadWords(data);
            return badWordsList;
        })
        .catch(() => {
            badWordsList = [];
            return badWordsList;
        })
        .finally(() => {
            badWordsLoading = null;
        });
    return badWordsLoading;
}

function containsBadWord(name) {
    if (!Array.isArray(badWordsList) || badWordsList.length === 0) return false;
    const normalized = normalizeForFilter(name);
    if (!normalized.compact) return false;

    for (const word of badWordsList) {
        const bad = normalizeForFilter(word);
        if (!bad.compact) continue;
        if (bad.compact.length <= 2) {
            if (normalized.tokens.includes(bad.compact)) return true;
            continue;
        }
        if (normalized.compact.includes(bad.compact)) return true;
        if (bad.spaced && normalized.spaced.includes(bad.spaced)) return true;
    }

    return false;
}

function isNameAllowed(name) {
    if (!name || !normalizePlayerName(name) || serverRefusedNames.has(name)) return false;
    if (!Array.isArray(badWordsList)) return true;
    return !containsBadWord(name);
}

function setupSecurityMeasures() {
    document.addEventListener('edugames:security-violation', (event) => {
        onDevToolsDetected(event.detail?.reason || 'global');
    });

    document.addEventListener('contextmenu', (e) => e.preventDefault());

    document.addEventListener('keydown', (e) => {
        const key = String(e.key || '').toLowerCase();
        const isF12 = e.key === 'F12';
        const isInspectCombo = e.ctrlKey && e.shiftKey && (key === 'i' || key === 'j' || key === 'c');
        const isViewSource = e.ctrlKey && (key === 'u' || key === 's');

        if (isF12 || isInspectCombo || isViewSource) {
            e.preventDefault();
            e.stopPropagation();
            onDevToolsDetected('shortcut');
            return false;
        }
    }, true);
}

function onDevToolsDetected(reason = 'unknown') {
    if (devtoolsDetected) return;
    devtoolsDetected = true;

    if (!mpSession) homeCardRound.pause();
    canClick = false;
    clearInterval(roundTimer);

    const msg = tr('devtoolsPaused', 'Developer tools detected. Game paused.');
    if (statusText) {
        statusText.innerText = msg;
    }

    try {
        alert(msg);
    } catch (e) {}

    setTimeout(() => {
        devtoolsDetected = false;
    }, 1500);
}

function getLocalHighScore() {
    const stored = localStorage.getItem(STORAGE_KEY);
    return stored ? parseInt(stored, 10) : 0;
}

function getServerHighScore() {
    return Number(serverBest?.score || 0);
}

function saveLocalHighScore(newScore) {
    const currentHigh = getLocalHighScore();
    if (newScore > currentHigh) {
        localStorage.setItem(STORAGE_KEY, newScore.toString());
        return true;
    }
    return false;
}

function applyPersonalBest(entry) {
    serverBest = entry && typeof entry === 'object'
        ? {
            username: String(entry.username || ''),
            level: Number(entry.level || 0),
            score: Number(entry.score || 0),
            time: Number(entry.time || 0)
        }
        : null;
    updateHighScoreDisplay();
}

function updateHighScoreDisplay() {
    if (highScoreDisplay) {
        highScoreDisplay.innerText = getServerHighScore();
    }
}

function buildBoard() {
    if (!board) return;
    integritySuspended = true;
    board.innerHTML = '';
    setBoardPhase('play');
    tileStateMap = new WeakMap();

    const size = getGridSize(level);
    const total = size * size;
    const oddIndex = rand(0, total - 1);
    const colors = buildColors(level);
    oddTile = null;

    board.style.setProperty('--grid-size', String(size));
    expectedTileCount = total;

    for (let i = 0; i < total; i++) {
        const tile = document.createElement('div');
        tile.className = 'color-tile';
        if (i === oddIndex) {
            oddTile = tile;
        }
        const tileColor = i === oddIndex ? colors.odd : colors.base;
        tile.style.setProperty('--tile-color', tileColor, 'important');
        recordTileState(tile, tileColor, i === oddIndex);
        board.appendChild(tile);
    }
    integritySuspended = false;
    integrityGraceUntil = performance.now() + INTEGRITY_GRACE_MS;
    startIntegrityWatcher();
}

function buildPreviewBoard() {
    if (!board) return;

    stopIntegrityWatcher();
    integritySuspended = true;
    board.innerHTML = '';
    board.style.setProperty('--grid-size', '3');
    expectedTileCount = 9;
    oddTile = null;
    tileStateMap = new WeakMap();

    for (let i = 0; i < expectedTileCount; i++) {
        const tile = document.createElement('div');
        tile.className = 'color-tile is-hidden-preview';
        const tileColor = 'rgba(71, 85, 105, 0.18)';
        tile.style.setProperty('--tile-color', tileColor, 'important');
        recordTileState(tile, tileColor, false);
        board.appendChild(tile);
    }

    setBoardPhase('idle');
    integritySuspended = false;
}

function updateTimerBadge(time) {
    if (!timerDisplay) return;
    timerDisplay.innerText = time;
    timerDisplay.classList.remove('warning', 'danger');
    if (time <= 3) {
        timerDisplay.classList.add('danger');
    } else if (time <= 6) {
        timerDisplay.classList.add('warning');
    }
}

function startTimer() {
    clearInterval(roundTimer);
    roundTimer = setInterval(() => {
        timeLeft = Math.max(0, timeLeft - 1);
        updateTimerBadge(timeLeft);
        if (timerBar) {
            timerBar.style.width = `${(timeLeft / MAX_TIME) * 100}%`;
        }
        if (timeLeft <= 0) {
            clearInterval(roundTimer);
            playSound(sounds.gameOver);
            showResult('timeout', {
                revealOdd: true
            });
        }
    }, 1000);
}

function startRound() {
    canClick = true;
    updateTimerBadge(timeLeft);
    if (timerBar) timerBar.style.width = `${(timeLeft / MAX_TIME) * 100}%`;
    if (statusText) statusText.innerText = tr('statusFind', 'Find the different color');
    buildBoard();
}

function revealOddTile() {
    if (oddTile) {
        setBoardPhase('reveal');
        oddTile.classList.add('reveal');
    }
}

function getPlayerName() {
    return playerNameValue;
}

function draftPlayerName() {
    return nameInput ? nameInput.value.trim() : playerNameValue;
}

function setPlayerName(name) {
    playerNameValue = String(name || '').trim();
    persistPlayerName(playerNameValue);

    if (nameInput) {
        nameInput.value = playerNameValue;
    }

    if (playerDisplayName) {
        playerDisplayName.textContent = playerNameValue || tr('namePlaceholder', 'Enter your name');
        playerDisplayName.classList.toggle('is-placeholder', playerNameValue === '');
    }
}

function getIdentityName() {
    const direct = getPlayerName();
    if (direct) {
        return direct;
    }

    const stored = readStoredPlayerName();
    if (stored) {
        return stored;
    }

    return CURRENT_USER_NAME && CURRENT_USER_NAME.trim() !== ''
        ? CURRENT_USER_NAME.trim()
        : '';
}

function buildLeaderboardUrl() {
    const name = getIdentityName();
    const url = new URL(LEADERBOARD_ENDPOINT, window.location.origin);
    if (!CURRENT_USER_NAME && name && isNameAllowed(name)) {
        url.searchParams.set('username', name);
    }
    return url.toString();
}

function setNewRecordText(visible) {
    const newRecordText = document.getElementById('new-record-text');
    if (!newRecordText) return;
    if (visible) {
        newRecordText.innerText = tr('newRecord', 'You set a new record!');
        newRecordText.style.display = 'block';
        return;
    }
    newRecordText.style.display = 'none';
}

function showNameRequired() {
    if (playerNameHint) {
        playerNameHint.textContent = tr('nameHint', 'Enter your name for the leaderboard.');
        playerNameHint.classList.add('error');
        nameInput?.setAttribute('aria-invalid', 'true');
    }
}

function nameRefusalText(name = '') {
    const refusal = serverRefusedNames.get(name) || (name && !normalizePlayerName(name) ? 'invalid' : 'forbidden');

    return refusal === 'invalid'
        ? tr('nameInvalid', 'Use letters or numbers in your name.')
        : tr('nameForbidden', 'This name contains blocked words. Please choose another one.');
}

function showNameForbidden(name = '') {
    if (playerNameHint) {
        playerNameHint.textContent = nameRefusalText(name);
        playerNameHint.classList.add('error');
        nameInput?.setAttribute('aria-invalid', 'true');
    }
}

function setStartNotice(message = '') {
    if (!startNotice) {
        return;
    }

    const next = String(message || '').trim();
    startNotice.textContent = next;
    startNotice.hidden = next === '';
}

function clearNameHint() {
    if (playerNameHint) {
        playerNameHint.textContent = tr('nameHint', 'Enter your name for the leaderboard.');
        playerNameHint.classList.remove('error');
        nameInput?.removeAttribute('aria-invalid');
    }
}

function updateNameState(rawValue) {
    const val = String(rawValue || '').trim();
    if (!val) {
        clearNameHint();
        return false;
    }
    if (!isNameAllowed(val)) {
        showNameForbidden(val);
        return false;
    }
    clearNameHint();
    return true;
}

function showNameSection() {
    if (identityCard) {
        identityCard.classList.remove('hidden');
    }
}

function hideNameSection() {
    if (identityCard) {
        identityCard.classList.add('hidden');
    }
}

function canStartGame() {
    if (mpSettings && mpSettings.read().count >= 2) return true;
    return isNameAllowed(getPlayerName());
}

function syncNameModalDraft() {
    if (nameInput) {
        nameInput.value = playerNameValue;
    }

    clearNameHint();
}

function openNameModal({ focusInput = true } = {}) {
    if (!nameModal) {
        return;
    }

    syncNameModalDraft();
    nameModalUi?.openModal();
    loadBadWords().then(() => {
        updateNameState(draftPlayerName());
    });

    if (focusInput) {
        window.setTimeout(() => {
            nameInput?.focus();
            nameInput?.select();
        }, 0);
    }
}

function closeNameModal({ restoreFocus = true, clearPending = true } = {}) {
    if (!nameModal) {
        return;
    }

    nameModalUi?.closeModal({ restoreFocus });
    syncNameModalDraft();

    if (clearPending) {
        pendingAutoStart = false;
    }
}

function savePlayerName() {
    const nextName = draftPlayerName();

    if (!nextName) {
        showNameRequired();
        nameInput?.focus();
        return false;
    }

    if (!updateNameState(nextName)) {
        nameInput?.focus();
        return false;
    }

    const changed = nextName !== playerNameValue;
    setPlayerName(nextName);
    closeNameModal({ clearPending: false });

    if (readyBtn) {
        readyBtn.disabled = !canStartGame();
    }

    if (changed) {
        loadLeaderboard();
    }

    if (pendingAutoStart) {
        pendingAutoStart = false;
        startGame();
    }

    return true;
}

function showStartState() {
    clearPendingFlow();
    clearInterval(roundTimer);
    gameOver = false;
    setRestartButtonVisible(false);
    setNewRecordText(false);
    if (gamePlay) gamePlay.classList.remove('hidden');
    if (timerSection) timerSection.classList.add('hidden');
    showNameSection();
    if (readyBtn) {
        readyBtn.disabled = !canStartGame();
        readyBtn.style.display = 'inline-flex';
    }
    if (gameContainer) {
        gameContainer.classList.add('is-start');
    }
    if (appRoot) {
        appRoot.dataset.screen = 'settings';
    }
    buildPreviewBoard();
    if (modalCard) {
        modalCard.dataset.result = 'neutral';
    }
    timeLeft = START_TIME;
    updateTimerBadge(timeLeft);
    if (timerBar) timerBar.style.width = `${(timeLeft / MAX_TIME) * 100}%`;
    updateHighScoreDisplay();
}

async function startGame() {
    if (mpSettings && mpSettings.read().count >= 2) {
        startMultiplayer();
        return;
    }
    if (roundStartInFlight) {
        return;
    }
    clearPendingFlow();
    const name = getPlayerName();
    if (!name) {
        showNameRequired();
        pendingAutoStart = true;
        openNameModal();
        return;
    }
    if (!isNameAllowed(name)) {
        showNameForbidden(name);
        pendingAutoStart = true;
        openNameModal();
        return;
    }
    clearNameHint();
    setStartNotice('');
    showResultFor('');

    if (readyBtn) {
        readyBtn.disabled = true;
        readyBtn.style.display = 'flex';
        readyBtn.setAttribute('aria-busy', 'true');
    }

    roundStartInFlight = true;
    setRestartBusy(true);
    try {
        await startServerRound(1);
    } catch (error) {
        closeResultModal();
        showStartState();
        if (error?.nameRefused) {
            serverRefusedNames.set(name, error.nameRefused);
            showNameForbidden(name);
            pendingAutoStart = true;
            openNameModal();
        } else if (!error?.guestGate) {
            setStartNotice(tr('roundBlocked', 'Secure game start failed. Please reload and try again.'));
        }
        if (readyBtn) {
            readyBtn.disabled = !canStartGame();
        }
        return;
    } finally {
        roundStartInFlight = false;
        readyBtn?.removeAttribute('aria-busy');
        setRestartBusy(false);
    }

    closeResultModal();

    gameRunId += 1;
    hideNameSection();
    playSound(sounds.intro);
    if (gamePlay) gamePlay.classList.remove('hidden');
    if (timerSection) timerSection.classList.remove('hidden');
    setRestartButtonVisible(false);
    if (readyBtn) {
        readyBtn.style.display = 'none';
    }
    if (gameContainer) {
        gameContainer.classList.remove('is-start');
    }
    if (appRoot) {
        appRoot.dataset.screen = 'play';
    }
    gameOver = false;
    level = 1;
    score = 0;
    timeLeft = START_TIME;
    gameStartAt = performance.now();
    lastDuration = 0;
    const scoreEl = document.getElementById('score-val');
    const levelEl = document.getElementById('level-val');
    if (scoreEl) scoreEl.innerText = '0';
    if (levelEl) levelEl.innerText = '1';
    updateHighScoreDisplay();
    startRound();
    startTimer();
    homeCardRound.start();
}

const colorsSettingsRoot = document.getElementById('colors-settings');
const mpStage = document.getElementById('mp-stage');

async function startMultiplayer() {
    if (mpStarting || !mpStage) return;
    mpStarting = true;
    try {
        await loadBadWords();
        const selection = mpSettings.read();
        if (reportBlockedMpNames(selection)) return;
        launchMultiplayer(selection);
    } finally {
        mpStarting = false;
    }
}

function mpNameInputs() {
    return Array.from(document.querySelectorAll('[data-mp-name]'));
}

function setMpNameError(input, message) {
    const error = input.closest('[data-mp-name-row]')?.querySelector('[data-mp-name-error]');
    if (error) {
        error.textContent = message;
        error.hidden = message === '';
    }
    if (message === '') input.removeAttribute('aria-invalid');
    else input.setAttribute('aria-invalid', 'true');
}

function reportBlockedMpNames(selection) {
    let first = null;

    mpNameInputs().forEach((input, index) => {
        const typed = String(selection.names[index] || '').trim();
        const blocked = index < selection.count && typed !== '' && !isNameAllowed(typed);
        setMpNameError(input, blocked ? tr('nameForbidden', 'This name contains blocked words. Please choose another one.') : '');
        if (blocked && !first) first = input;
    });
    first?.focus();

    return first !== null;
}

function launchMultiplayer(selection) {
    mpSession?.destroy();
    mpLastSelection = selection;
    setStartNotice('');
    mpStage.hidden = false;
    if (appRoot) appRoot.dataset.screen = 'multiplayer';
    mpSession = startMultiplayerSession({
        stage: mpStage,
        countdownPill: document.getElementById('mp-countdown'),
        resultUi: mpResultUi,
        stopUi: mpStopUi,
        result: {
            title: document.getElementById('mp-result-title'),
            list: document.getElementById('mp-ranking'),
        },
        selection,
        i18n: TEXT,
        title: tr('gameTitle', ''),
        playSound: (name) => playClip(sounds[name]),
        defaultNames: Array.from(document.querySelectorAll('[data-mp-name]')).map((input) => input.placeholder),
        isNameBlocked: (name) => !isNameAllowed(name),
        analytics: { endpoint: String(FREE_GAME_CONFIG.analyticsUrl || ''), playTokens },
        lockIcon: iconNode('mp-lock'),
        checkIcon: iconNode('mp-check'),
        timeIcon: iconNode('mp-time'),
    });
}

function exitMultiplayer() {
    mpSession?.destroy();
    mpSession = null;
    mpStopUi?.closeModal({ restoreFocus: false });
    mpResultUi?.closeModal({ restoreFocus: false });
    if (mpStage) mpStage.hidden = true;
    showStartState();
    readyBtn?.focus();
}

function updateScore() {
    const scoreEl = document.getElementById('score-val');
    if (scoreEl) scoreEl.innerText = score;
}

function updateLevel() {
    const levelEl = document.getElementById('level-val');
    if (levelEl) levelEl.innerText = Math.min(level, MAX_LEVEL);
}

function handleCorrect(tile) {
    if (tile) tile.classList.add('correct');
    playSound(sounds.correct);
    score += 10;
    updateScore();
    roundProgress.report(colorsRoundToken, score);
    level++;
    timeLeft = Math.min(timeLeft + 2, MAX_TIME);
    updateLevel();
    if (level > MAX_LEVEL) {
        showResult('victory');
        return;
    }
    canClick = false;
    startRound();
}

function handleWrong(tile) {
    if (tile) tile.classList.add('wrong');
    playWrongSequence();
    showResult('wrong', {
        revealOdd: true
    });
}

function showResult(reason, options = {}) {
    if (gameOver) return;
    gameOver = true;
    if (reason === 'tamper') homeCardRound.stop();
    else homeCardRound.finish();
    showResultFor(colorsRoundToken);
    flushGuestGate();
    clearPendingFlow();
    canClick = false;
    clearInterval(roundTimer);
    setRestartButtonVisible(reason !== 'victory');
    const activeRunId = gameRunId;

    const revealOdd = Boolean(options.revealOdd);
    const delayMs = Number.isFinite(options.delayMs) ? Math.max(0, options.delayMs) : 5000;
    const shouldDelay = delayMs > 0;

    if (revealOdd) {
        revealOddTile();
    }

    const evaluate = () => {
        if (!gameStartAt) {
            gameStartAt = performance.now();
        }
        lastDuration = Math.max(1, Math.round((performance.now() - gameStartAt) / 1000));
        const safeLevel = Math.min(level, MAX_LEVEL);
        const safeScore = score;
        const minDuration = minDurationForScore(safeLevel, safeScore);
        const suspicious =
            isScoreMismatch(safeLevel, safeScore) ||
            (minDuration > 0 && (lastDuration + 1) < minDuration);

        return { safeLevel, suspicious, previousBestScore: Math.max(getLocalHighScore(), getServerHighScore()) };
    };

    const finalize = () => {
        if (activeRunId !== gameRunId || !gameOver) {
            return;
        }
        const { safeLevel, suspicious, previousBestScore } = evaluate();
        let finalReason = reason;
        if (finalReason !== 'tamper' && suspicious) {
            finalReason = 'tamper';
        }
        let title = '';
        let message = '';
        let iconType = finalReason;
        if (finalReason === 'timeout') {
            title = tr('timeoutTitle', 'Time is up!');
            message = tr('timeoutMessage', 'Decide faster. You can do better next time.');
        } else if (finalReason === 'wrong') {
            title = tr('wrongTitle', 'Wrong color!');
            message = tr('wrongMessage', 'Stay focused and try to spot the different shade.');
        } else if (finalReason === 'tamper') {
            title = tr('tamperTitle', 'Game interference!');
            message = tr('tamperMessage', 'External code interference was detected. The game was stopped.');
            iconType = 'wrong';
        } else if (finalReason === 'victory') {
            title = tr('victoryTitle', 'Excellent!');
            message = tr('victoryMessage', 'You completed all levels successfully!');
        }
        saveLocalHighScore(score);

        if (resultIcon) {
            const percent = Math.round((safeLevel / MAX_LEVEL) * 100);
            resultIcon.className = 'modal-icon ' + iconType;
            resultIcon.replaceChildren();
            const resultIconNode = iconNode(resultIconName(finalReason, percent));
            if (resultIconNode) {
                resultIcon.appendChild(resultIconNode);
            }
        }
        if (modalCard) {
            modalCard.dataset.result = finalReason;
        }
        const titleEl = document.getElementById('result-title');
        if (titleEl) titleEl.innerText = title;
        const scoreEl = document.getElementById('result-score');
        if (scoreEl) scoreEl.innerText = score;
        const msgEl = document.getElementById('result-motivation');
        if (msgEl) msgEl.innerText = message;

        const finalLevel = safeLevel;
        const finalLevelEl = document.getElementById('final-level');
        const finalTimeEl = document.getElementById('final-time');
        if (finalLevelEl) finalLevelEl.innerText = finalLevel;
        if (finalTimeEl) finalTimeEl.innerText = formatText(tr('secondsFormat', ':count s'), { count: lastDuration });

        const newRecordText = document.getElementById('new-record-text');
        if (newRecordText) newRecordText.style.display = 'none';

        updateHighScoreDisplay();
        if (pageUi) {
            pageUi.openModal();
        } else if (modal) {
            modal.classList.add('is-open');
        }
        if (!suspicious && score > 0) {
            submitScore(lastDuration, previousBestScore);
        }
    };

    if (shouldDelay) {
        pendingResultSubmit = () => {
            const { suspicious, previousBestScore } = evaluate();
            if (!suspicious && score > 0) {
                submitScore(lastDuration, previousBestScore);
            }
        };
        resultModalTimeout = window.setTimeout(() => {
            resultModalTimeout = 0;
            pendingResultSubmit = null;
            finalize();
        }, delayMs);
        return;
    }
    finalize();
}

function closeResultModal() {
    if (pageUi) {
        pageUi.closeModal();
        return;
    }
    modal?.classList.remove('is-open');
}

function resetGame() {
    if (roundStartInFlight) {
        return;
    }
    clearPendingFlow();
    level = 1;
    score = 0;
    timeLeft = START_TIME;
    gameStartAt = 0;
    lastDuration = 0;
    gameOver = false;
    submitLocked = false;
    submitInFlight = false;
    nextAnswerAllowedAt = 0;
    setBoardPhase('idle');
    startGame();
}

function safeJsonParse(raw) {
    if (!raw) return null;
    let text = String(raw).trim();
    if (text.charCodeAt(0) === 0xFEFF) {
        text = text.slice(1);
    }
    try {
        return JSON.parse(text);
    } catch (e) {}
    const start = text.indexOf('{');
    const end = text.lastIndexOf('}');
    if (start >= 0 && end > start) {
        try {
            return JSON.parse(text.slice(start, end + 1));
        } catch (e) {}
    }
    return null;
}

function renderLeaderboard(items) {
    const list = document.getElementById('leaderboard-list');
    const empty = document.getElementById('leaderboard-empty');
    const status = document.getElementById('leaderboard-status');
    if (!list || !empty || !status) return;

    list.innerHTML = '';
    if (!items || items.length === 0) {
        status.classList.add('hidden');
        empty.style.display = 'block';
        return;
    }

    status.classList.add('hidden');
    empty.style.display = 'none';

    items.forEach((item, idx) => {
        const rank = parseInt(item.rank || (idx + 1), 10);
        const rankClass = rank === 1 ? 'gold' : rank === 2 ? 'silver' : rank === 3 ? 'bronze' : '';
        const rankIcon = rank <= 3 ? 'rank-top' : 'rank-plain';

        const row = document.createElement('div');
        row.className = 'leaderboard-item';

        const left = document.createElement('div');
        left.className = 'leaderboard-left';

        const rankEl = document.createElement('div');
        rankEl.className = `leaderboard-rank ${rankClass}`;
        const icon = iconNode(rankIcon);
        const rankNum = document.createElement('span');
        rankNum.textContent = rank;
        if (icon) rankEl.appendChild(icon);
        rankEl.appendChild(rankNum);

        const nameWrap = document.createElement('div');
        const nameEl = document.createElement('div');
        nameEl.className = 'leaderboard-name';
        nameEl.textContent = item.username || tr('leaderboardAnonymous', 'Anonymous');
        const metaEl = document.createElement('div');
        metaEl.className = 'leaderboard-meta';
        const levelVal = parseInt(item.level || 0, 10);
        metaEl.textContent = formatText(tr('leaderboardLevel', 'Level :level'), { level: levelVal });
        nameWrap.appendChild(nameEl);
        nameWrap.appendChild(metaEl);

        left.appendChild(rankEl);
        left.appendChild(nameWrap);

        const scoreWrap = document.createElement('div');
        scoreWrap.className = 'leaderboard-score';
        const countEl = document.createElement('div');
        countEl.className = 'count';
        const scoreVal = item.score ?? 0;
        countEl.textContent = scoreVal;
        const timeEl = document.createElement('div');
        timeEl.className = 'time';
        timeEl.textContent = formatText(tr('secondsFormat', ':count s'), { count: item.time || 0 });
        scoreWrap.appendChild(countEl);
        scoreWrap.appendChild(timeEl);

        row.appendChild(left);
        row.appendChild(scoreWrap);
        list.appendChild(row);
    });
}

function applyLeaderboardSnapshot(snapshot) {
    const status = document.getElementById('leaderboard-status');

    if (!snapshot || typeof snapshot !== 'object') {
        return false;
    }

    if (status) {
        status.textContent = '';
        status.classList.add('hidden');
    }

    renderLeaderboard(snapshot.rankings || []);
    applyPersonalBest(snapshot.personal_best || null);

    return true;
}

async function loadLeaderboard() {
    const status = document.getElementById('leaderboard-status');
    const empty = document.getElementById('leaderboard-empty');
    if (status) {
        status.textContent = tr('leaderboardLoading', 'Loading...');
        status.classList.remove('hidden');
    }
    if (empty) empty.style.display = 'none';

    try {
        const res = await fetch(buildLeaderboardUrl(), {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': CSRF_VALUE
            }
        });
        if (!res.ok) {
            throw new Error(`Leaderboard request failed with ${res.status}`);
        }
        const raw = await res.text();
        const data = safeJsonParse(raw);
        if (data && Array.isArray(data.rankings)) {
            renderLeaderboard(data.rankings);
            applyPersonalBest(data.personal_best || null);
        } else if (status) {
            status.textContent = tr('leaderboardFailed', 'Could not load the leaderboard.');
        }
    } catch (e) {
        if (status) {
            status.textContent = tr('leaderboardFailed', 'Could not load the leaderboard.');
        }
    }
}

function clearScoreSaveNotice() {
    const notice = document.getElementById('score-save-notice');

    if (!notice) {
        return;
    }

    notice.hidden = true;
    notice.textContent = '';
}

function showScoreSaveNotice(roundToken, message = '') {
    const notice = document.getElementById('score-save-notice');

    if (!notice || !roundToken || roundToken !== resultRoundOnScreen) {
        return;
    }

    notice.textContent = message || tr('scoreNotSaved', 'This result was not saved to the leaderboard. Check your connection and play again.');
    notice.hidden = false;
    notice.parentElement?.scrollIntoView?.({ block: 'nearest' });
}

function showResultFor(roundToken) {
    resultRoundOnScreen = String(roundToken || '');
    clearScoreSaveNotice();
}

async function submitScore(durationSeconds, previousBestScore) {
    if (submitLocked || submitInFlight || !colorsRoundToken) {
        return;
    }

    const roundToken = colorsRoundToken;
    const finalScore = score;
    const finalLevel = Math.min(level, MAX_LEVEL);
    const name = getPlayerName();
    if (!name) {
        showNameRequired();
        return;
    }
    if (!isNameAllowed(name)) {
        showNameForbidden(name);
        return;
    }

    clearNameHint();
    setPlayerName(name);

    const fields = {
        score: finalScore,
        level: finalLevel,
        duration: durationSeconds,
        round_token: roundToken,
        result_token: generateResultToken(),
        username: name
    };

    submitInFlight = true;
    try {
        await roundProgress.flush(roundToken);

        const { response, data } = await sendFreeGameRequest({
            url: LEADERBOARD_ENDPOINT,
            playTokens,
            fields: () => fields,
            form: true,
        });

        if (response?.ok && data && data.ok && Array.isArray(data.rankings)) {
            renderLeaderboard(data.rankings);
            applyPersonalBest(data.personal_best || null);
            if (roundToken === resultRoundOnScreen) {
                setNewRecordText(Boolean(data.updated) && finalScore > previousBestScore);
            }
            submitLocked = true;
        } else {
            const refusal = usernameRefusal(response?.status, data);
            if (refusal) {
                serverRefusedNames.set(name, refusal);
                showNameForbidden(name);
            }
            showScoreSaveNotice(roundToken, refusal ? nameRefusalText(name) : '');
        }
    } catch (e) {
        showScoreSaveNotice(roundToken);
    } finally {
        if (colorsRoundToken === roundToken) {
            colorsRoundToken = '';
        }
        submitInFlight = false;
    }
}

function initLeaderboard() {
    const saved = readStoredPlayerName();
    const initialName = saved || (CURRENT_USER_NAME && CURRENT_USER_NAME.trim() !== '' ? CURRENT_USER_NAME.trim() : '');

    if (initialName) {
        setPlayerName(initialName);
    } else if (playerDisplayName) {
        playerDisplayName.textContent = tr('namePlaceholder', 'Enter your name');
        playerDisplayName.classList.add('is-placeholder');
    }

    if (nameInput) {
        nameInput.addEventListener('input', () => {
            updateNameState(nameInput.value);
        });
    }

    showNameSection();

    if (readyBtn) {
        readyBtn.disabled = !canStartGame();
    }

    if (!applyLeaderboardSnapshot(INITIAL_LEADERBOARD)) {
        loadLeaderboard();
    }
}

if (board) {
    board.addEventListener('click', (e) => {
        if (!canClick) return;
        const tile = e.target.closest('.color-tile');
        if (!tile) return;
        if (tile.classList.contains('correct') || tile.classList.contains('wrong')) return;

        const now = performance.now();
        if (now < nextAnswerAllowedAt) {
            return;
        }
        nextAnswerAllowedAt = now + getMinAnswerIntervalMs();

        const state = tileStateMap.get(tile);
        if (!state) {
            registerIntegrityViolation();
            checkBoardIntegrity();
            return;
        }
        const isOdd = state.isOdd === true;
        if (isOdd) {
            handleCorrect(tile);
        } else {
            handleWrong(tile);
        }
    });
}

if (readyBtn) {
    readyBtn.addEventListener('click', () => {
        if (readyBtn.disabled) return;
        startGame();
    });
}

if (restartInlineBtn) {
    restartInlineBtn.addEventListener('click', resetGame);
}

if (resultRestartBtn) {
    resultRestartBtn.addEventListener('click', resetGame);
}

editNameBtn?.addEventListener('click', () => openNameModal());
nameSaveBtn?.addEventListener('click', () => savePlayerName());
nameModalCloseButtons.forEach((button) => {
    button.addEventListener('click', () => closeNameModal());
});
nameModal?.addEventListener('click', (event) => {
    if (event.target === nameModal) {
        closeNameModal();
    }
});
nameInput?.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
        event.preventDefault();
        savePlayerName();
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        closeNameModal();
    }
});

pageUi = initFreeGamePage({
    rootSelector: '[data-free-game-page]',
    modalSelector: '#modal',
    lockBody: true,
    onCloseRequest: () => closeResultModal(),
});
nameModalUi = initFreeGamePage({
    rootSelector: null,
    modalSelector: '#name-modal',
    lockBody: true,
    onCloseRequest: () => closeNameModal(),
});

mpStopUi = initFreeGamePage({
    rootSelector: null,
    modalSelector: '#mp-stop-modal',
    lockBody: true,
    onCloseRequest: () => {
        mpStopUi.closeModal();
        mpSession?.resume();
    },
});
mpResultUi = initFreeGamePage({
    rootSelector: null,
    modalSelector: '#mp-result-modal',
    lockBody: true,
    onCloseRequest: () => exitMultiplayer(),
});
document.getElementById('mp-stop')?.addEventListener('click', () => {
    mpSession?.pause();
    mpStopUi.openModal();
});
document.getElementById('mp-stop-confirm')?.addEventListener('click', () => exitMultiplayer());
document.getElementById('mp-result-again')?.addEventListener('click', () => {
    mpResultUi.closeModal({ restoreFocus: false });
    launchMultiplayer(mpLastSelection);
});
document.getElementById('mp-result-setup')?.addEventListener('click', () => exitMultiplayer());
if (colorsSettingsRoot) {
    colorsSettingsRoot.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mp-name')) setMpNameError(event.target, '');
    });
    mpSettings = initMultiplayerSettings({
        root: colorsSettingsRoot,
        onChange: () => {
            if (readyBtn) readyBtn.disabled = !canStartGame();
        },
    });
}

const leaderboardModal = document.getElementById('leaderboard-modal');
const leaderboardOpenBtn = document.getElementById('colors-leaderboard-btn');
const leaderboardModalUi = initFreeGamePage({
    rootSelector: null,
    modalSelector: '#leaderboard-modal',
    lockBody: true,
    onCloseRequest: () => leaderboardModalUi.closeModal(),
});
leaderboardOpenBtn?.addEventListener('click', () => {
    if (!leaderboardModal) return;
    leaderboardModalUi.openModal();
    loadLeaderboard();
});
document.getElementById('result-leaderboard-btn')?.addEventListener('click', () => {
    if (!leaderboardModal) return;
    closeResultModal();
    leaderboardModalUi.openModal();
    loadLeaderboard();
});
initViewControls({
    controls: document.getElementById('colors-view-controls'),
    toggle: document.getElementById('colors-view-settings'),
    panel: document.getElementById('colors-view-panel'),
    fullscreenButton: document.getElementById('colors-fullscreen'),
    fullscreenTarget: document.querySelector('.free-game-app'),
    labels: {
        enter: tr('fullscreenEnter', 'Full screen'),
        exit: tr('fullscreenExit', 'Exit full screen'),
    },
});

window.closeResultModal = closeResultModal;
window.resetGame = resetGame;

updateHighScoreDisplay();
initLeaderboard();
if (FREE_GAME_CONFIG.securityEnabled === true) {
    setupSecurityMeasures();
}
showStartState();
})();

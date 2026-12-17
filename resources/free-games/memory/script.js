import { initFreeGamePage } from '../shared/page-ui';
import { initViewControls } from '../shared/view-controls';
import { normalizePlayerName, readSharedPlayerName as readStoredPlayerName, persistSharedPlayerName as persistPlayerName } from '../shared/player-name';
import { createRoundProgressReporter } from '../shared/round-progress';
import { createPlayTokenStore, usernameRefusal } from '../shared/play-token';
import { sendFreeGameRequest } from '../shared/round-request';
import { playClip } from '../shared/sound';
import { GAME_TIME_SECONDS, PREP_TIME_SECONDS, buildSequence } from './core';
import { initMultiplayerSettings } from './multiplayer-settings';
import { startMultiplayerSession } from './multiplayer';
import { armGuestGate, flushGuestGate, gateRefusalError, gateRefusedRound } from '../shared/guest-gate-rail.js';

let level = 1;
let mpSettings = null;
let mpSession = null;
let mpLastSelection = null;
let mpStarting = false;
let mpStopUi = null;
let mpResultUi = null;
const FREE_GAME_CONFIG = window.__FREE_GAME_CONFIG__ || {};
let score = 0;
let sequence = [];
let userStep = 1;
let canClick = false;
let prepTimer = null;
let gameTimer = null;
let gameTimeLeft = 30;
let prepTimeLeft = 10;
let gameStartAt = 0;
let lastDuration = 0;
let gameOver = false;
let levelAdvanceTimeout = 0;
let resultModalTimeout = 0;
let gameRunId = 0;
const MAX_CORRECTS_PER_SECOND = 2.5;

const STORAGE_KEY = 'edugames:free-games:memory:high-score';
const MAX_LEVEL = 10;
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
    statusMemorize: 'Memorize the numbers',
    statusRepeat: 'Press in order',
    startLabel: 'Start',
    readyLabel: 'Ready',
    timeoutTitle: 'Time is up!',
    wrongTitle: 'Wrong move!',
    tamperTitle: 'Game interference!',
    tamperMessage: 'The result was recorded too quickly. The game was stopped.',
    victoryTitle: 'Congratulations!',
    feedbackStart: 'A good start. Practice again to strengthen your memory.',
    feedbackGrowing: 'Not bad. A bit more practice will improve your result.',
    feedbackMid: 'Solid result. Your memory is working well, keep going.',
    feedbackGood: 'Great job. Your memory is strong.',
    feedbackGreat: 'Excellent result. You are very close to a perfect run.',
    feedbackPerfect: 'Perfect. You completed every level like a memory master!',
    roundBlocked: 'Secure game start failed. Please reload and try again.',
    ...(FREE_GAME_CONFIG.i18n || {})
});
const playTokens = createPlayTokenStore({
    endpoint: String(FREE_GAME_CONFIG.playTokenUrl || ''),
    csrfToken: CSRF_VALUE,
    initial: typeof MEMORY_PLAY_TOKEN !== 'undefined' ? MEMORY_PLAY_TOKEN : '',
});
let memoryRoundToken = '';
let devtoolsDetected = false;
let submitLocked = false;
let submitInFlight = false;
const serverRefusedNames = new Map();
let resultRoundOnScreen = '';
let roundStartInFlight = false;
let pendingAutoStart = false;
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

const grid = document.getElementById('grid');
const timerDisplay = document.getElementById('timer-display');
const timerBar = document.getElementById('timer-bar');
const timerSection = document.querySelector('.timer-section');
const readyBtn = document.getElementById('ready-btn');
const prepSkipBtn = document.getElementById('prep-skip-btn');
const statusText = document.getElementById('status-text');
const startNotice = document.getElementById('start-notice');
const gamePlay = document.getElementById('game-play');
const modal = document.getElementById('modal');
const modalCard = modal?.querySelector('.modal-card');
const resultIcon = document.getElementById('result-icon');
const gameContainer = document.querySelector('.game-container');
const appRoot = document.querySelector('.free-game-app');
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

function clearPendingFlow() {
    if (levelAdvanceTimeout) {
        clearTimeout(levelAdvanceTimeout);
        levelAdvanceTimeout = 0;
    }
    if (resultModalTimeout) {
        clearTimeout(resultModalTimeout);
        resultModalTimeout = 0;
    }
}

function setBoardInteraction(enabled, options = {}) {
    if (!grid) return;
    const resultLocked = !!options.resultLocked;
    grid.classList.toggle('is-locked', !enabled);
    grid.classList.toggle('is-result-locked', resultLocked);
    grid.setAttribute('aria-disabled', enabled ? 'false' : 'true');
}

function setBoardPhase(phase) {
    if (!grid) return;
    grid.dataset.phase = phase || 'idle';
}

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

function maxCorrectForLevel(levelValue) {
    const safeLevel = Math.max(1, Math.min(MAX_LEVEL, levelValue));
    const completed = Math.max(0, safeLevel - 1);
    const sumCompleted = Math.floor((completed * (completed + 1)) / 2) + (3 * completed);
    const maxInCurrent = safeLevel + 2;
    let maxCorrect = sumCompleted + maxInCurrent;
    if (safeLevel >= MAX_LEVEL) {
        maxCorrect = sumCompleted + (MAX_LEVEL + 3);
    }
    return maxCorrect;
}

function minDurationForScore(levelValue, scoreValue) {
    const correct = Math.max(0, Math.floor(scoreValue / 5));
    if (correct <= 0) return 0;
    const levelFactor = Math.min(0.2, Math.max(0, (levelValue - 1) * 0.01));
    const minSecPerCorrect = 0.35 + levelFactor;
    return Math.ceil(correct * minSecPerCorrect);
}

function isScoreMismatch(levelValue, scoreValue) {
    if (scoreValue < 0 || scoreValue % 5 !== 0) return true;
    const correct = Math.max(0, Math.floor(scoreValue / 5));
    const maxCorrect = maxCorrectForLevel(levelValue);
    return correct > maxCorrect;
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

    memoryRoundToken = String(data.round_token || '');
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

    canClick = false;
    clearInterval(gameTimer);
    clearInterval(prepTimer);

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
    const finalHighScore = document.getElementById('final-high-score');
    if (finalHighScore) {
        finalHighScore.innerText = getServerHighScore();
    }
}

function updateHighScoreDisplay() {
    if (highScoreDisplay) {
        highScoreDisplay.innerText = getServerHighScore();
    }
}

function buildGrid(showSequence) {
    grid.innerHTML = '';
    setBoardPhase(showSequence ? 'preview' : 'idle');
    for (let i = 0; i < 16; i++) {
        const card = document.createElement('div');
        card.className = 'card';
        card.dataset.val = '0';
        if (showSequence) {
            const idx = sequence.indexOf(i);
            if (idx !== -1) {
                card.innerText = idx + 1;
                card.classList.add('active');
                card.dataset.val = idx + 1;
            }
        } else {
            card.classList.add('hidden');
        }
        grid.appendChild(card);
    }
}

function buildPreviewGrid() {
    buildGrid(false);
    setBoardPhase('idle');
    setBoardInteraction(false);
}

function setStartButton(mode) {
    prepSkipBtn?.classList.toggle('hidden', mode !== 'ready');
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
        const scoreVal = item.score ?? item.count ?? 0;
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
    if (submitLocked || submitInFlight || !memoryRoundToken) {
        return;
    }

    const roundToken = memoryRoundToken;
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
        if (memoryRoundToken === roundToken) {
            memoryRoundToken = '';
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

function showStartState() {
    clearPendingFlow();
    gameOver = false;
    canClick = false;
    if (gamePlay) gamePlay.classList.remove('hidden');
    if (timerSection) timerSection.classList.add('hidden');
    setNewRecordText(false);
    showNameSection();
    setBoardInteraction(false);
    setBoardPhase('idle');
    setRestartButtonVisible(false);
    if (modalCard) {
        modalCard.dataset.result = 'neutral';
    }
    if (readyBtn) {
        readyBtn.disabled = !canStartGame();
        readyBtn.style.display = 'flex';
        setStartButton('start');
    }
    if (gameContainer) {
        gameContainer.classList.add('is-start');
    }
    if (appRoot) {
        appRoot.dataset.screen = 'settings';
    }
    buildGrid(false);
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
        setStartButton('start');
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
            setStartButton('start');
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
    if (readyBtn) {
        readyBtn.disabled = false;
        readyBtn.style.display = 'flex';
        setStartButton('ready');
    }
    if (gameContainer) {
        gameContainer.classList.remove('is-start');
    }
    if (appRoot) {
        appRoot.dataset.screen = 'play';
    }
    clearPendingFlow();
    setBoardInteraction(false);
    setRestartButtonVisible(false);
    gameStartAt = performance.now();
    initLevel();
}

function initLevel() {
    if (level > MAX_LEVEL) {
        showVictory();
        return;
    }

    clearInterval(prepTimer);
    clearInterval(gameTimer);
    clearPendingFlow();
    canClick = false;
    userStep = 1;
    gameTimeLeft = GAME_TIME_SECONDS;
    prepTimeLeft = PREP_TIME_SECONDS;
    readyBtn.style.display = 'flex';
    timerBar.style.width = '100%';
    setBoardInteraction(false);
    updateTimerBadge(prepTimeLeft, 'prep');
    updateHighScoreDisplay();

    if (!canStartGame()) {
        const currentName = getPlayerName();
        if (!currentName) {
            showNameRequired();
        } else {
            showNameForbidden();
        }
        showStartState();
        return;
    }

    readyBtn.disabled = false;
    setStartButton('ready');
    clearNameHint();

    sequence = buildSequence(level);

    buildGrid(true);
    startPrepCountdown();
}

function updateTimerBadge(time, type) {
    timerDisplay.innerText = time;
    timerDisplay.classList.remove('warning', 'danger');

    if (type === 'game') {
        if (time <= 5) {
            timerDisplay.classList.add('danger');
        } else if (time <= 10) {
            timerDisplay.classList.add('warning');
        }
    }
}

function startPrepCountdown() {
    statusText.innerText = tr('statusMemorize', 'Memorize the numbers');
    clearInterval(prepTimer);

    prepTimer = setInterval(() => {
        prepTimeLeft--;
        updateTimerBadge(prepTimeLeft, 'prep');
        timerBar.style.width = `${(prepTimeLeft / 10) * 100}%`;

        if (prepTimeLeft <= 0) {
            hideNumbers();
        }
    }, 1000);
}

const memorySettingsRoot = document.getElementById('memory-settings');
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
        skipIcon: iconNode('mp-skip'),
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

readyBtn.onclick = () => {
    if (readyBtn.disabled) return;
    startGame();
};

prepSkipBtn?.addEventListener('click', hideNumbers);

function hideNumbers() {
    if (readyBtn.disabled || gameOver) return;
    clearInterval(prepTimer);
    setStartButton('start');
    setBoardPhase('play');

    document.querySelectorAll('.card').forEach(card => {
        if (card.dataset.val) {
            card.classList.remove('active');
            card.classList.add('hidden');
        }
    });

    canClick = true;
    setBoardInteraction(true);
    startPlayTimer();
}

function revealSequenceNumbers() {
    setBoardPhase('reveal');
    document.querySelectorAll('.card').forEach(card => {
        const val = parseInt(card.dataset.val || '0', 10);
        if (val > 0) {
            card.innerText = val;
            card.classList.remove('hidden');
            card.classList.remove('correct');
            if (!card.classList.contains('wrong')) {
                card.classList.add('active');
            }
        }
    });
}

function startPlayTimer() {
    clearInterval(gameTimer);
    statusText.innerText = tr('statusRepeat', 'Press in order');
    timerBar.style.width = '100%';
    updateTimerBadge(gameTimeLeft, 'game');

    gameTimer = setInterval(() => {
        gameTimeLeft--;
        updateTimerBadge(gameTimeLeft, 'game');
        timerBar.style.width = `${(gameTimeLeft / 30) * 100}%`;

        if (gameTimeLeft <= 0) {
            clearInterval(gameTimer);
            showResult('timeout', {
                revealSequence: true
            });
        }
    }, 1000);
}

grid.onclick = (e) => {
    if (!canClick || gameOver) return;
    const card = e.target.closest('.card');
    if (!card) return;
    if (card.classList.contains('correct')) return;

    const val = parseInt(card.dataset.val || '0', 10);

    if (val === userStep && val !== 0) {
        card.classList.remove('hidden');
        card.classList.add('correct');
        playSound(sounds.correct);
        score += 5;
        document.getElementById('score-val').innerText = score;
        roundProgress.report(memoryRoundToken, score);
        userStep++;

        if (userStep > sequence.length) {
            clearInterval(gameTimer);
            canClick = false;
            setBoardInteraction(false);
            level++;
            document.getElementById('level-val').innerText = Math.min(level, MAX_LEVEL);
            levelAdvanceTimeout = setTimeout(() => {
                levelAdvanceTimeout = 0;
                if (!gameOver) {
                    initLevel();
                }
            }, 600);
        }
    } else {
        card.classList.add('wrong');
        playWrongSequence();
        showResult('wrong', {
            revealSequence: true
        });
    }
};

function showResult(reason, options = {}) {
    if (gameOver) return;
    gameOver = true;
    showResultFor(memoryRoundToken);
    flushGuestGate();
    canClick = false;
    clearInterval(gameTimer);
    clearInterval(prepTimer);
    clearPendingFlow();
    setBoardInteraction(false, {
        resultLocked: true
    });
    setRestartButtonVisible(true);
    if (options.revealSequence) {
        revealSequenceNumbers();
    }

    const delayMs = Number.isFinite(options.delayMs) ? Math.max(0, options.delayMs) : 5000;
    const activeRunId = gameRunId;

    if (!gameStartAt) {
        gameStartAt = performance.now();
    }
    lastDuration = Math.max(1, Math.round((performance.now() - gameStartAt) / 1000));

    const safeLevel = Math.min(level, MAX_LEVEL);
    const safeScore = score;
    const correctCount = Math.max(0, Math.floor(safeScore / 5));
    const minDuration = minDurationForScore(safeLevel, safeScore);
    const suspicious =
        isScoreMismatch(safeLevel, safeScore) ||
        (minDuration > 0 && (lastDuration + 1) < minDuration) ||
        (lastDuration > 0 && (correctCount / lastDuration) > MAX_CORRECTS_PER_SECOND);

    let finalReason = reason;
    if (finalReason !== 'tamper' && suspicious) {
        finalReason = 'tamper';
    }

    const finalLevel = safeLevel;
    const percent = Math.round((finalLevel / MAX_LEVEL) * 100);
    let title = '';
    let message = '';
    let iconType = finalReason;

    if (finalReason === 'timeout') {
        title = tr('timeoutTitle', 'Time is up!');
    } else if (finalReason === 'wrong') {
        title = tr('wrongTitle', 'Wrong move!');
    } else if (finalReason === 'tamper') {
        title = tr('tamperTitle', 'Game interference!');
        message = tr('tamperMessage', 'The result was recorded too quickly. The game was stopped.');
        iconType = 'wrong';
    } else if (finalReason === 'victory') {
        title = tr('victoryTitle', 'Congratulations!');
    }

    if (finalReason !== 'tamper') {
        if (percent <= 20) {
            message = tr('feedbackStart', 'A good start. Practice again to strengthen your memory.');
        } else if (percent <= 40) {
            message = tr('feedbackGrowing', 'Not bad. A bit more practice will improve your result.');
        } else if (percent <= 60) {
            message = tr('feedbackMid', 'Solid result. Your memory is working well, keep going.');
        } else if (percent <= 80) {
            message = tr('feedbackGood', 'Great job. Your memory is strong.');
        } else if (percent < 100) {
            message = tr('feedbackGreat', 'Excellent result. You are very close to a perfect run.');
        } else {
            message = tr('feedbackPerfect', 'Perfect. You completed every level like a memory master!');
        }
    }

    const previousBestScore = Math.max(getLocalHighScore(), getServerHighScore());
    if (!suspicious) {
        saveLocalHighScore(score);
    }

    if (resultIcon) {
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
    document.getElementById('result-title').innerText = title;
    document.getElementById('result-percent').innerText = `${percent}%`;
    document.getElementById('result-motivation').innerText = message;
    document.getElementById('final-level').innerText = finalLevel;
    document.getElementById('final-score').innerText = score;
    document.getElementById('final-high-score').innerText = getServerHighScore();
    setNewRecordText(false);

    updateHighScoreDisplay();
    if (!suspicious && score > 0) {
        submitScore(lastDuration, previousBestScore);
    }
    if (delayMs > 0) {
        resultModalTimeout = setTimeout(() => {
            resultModalTimeout = 0;
            if (activeRunId !== gameRunId || !gameOver) return;
            if (pageUi) {
                pageUi.openModal();
            } else if (modal) {
                modal.classList.add('is-open');
            }
        }, delayMs);
    } else {
        if (activeRunId !== gameRunId || !gameOver) {
            return;
        }
        if (pageUi) {
            pageUi.openModal();
        } else if (modal) {
            modal.classList.add('is-open');
        }
    }
}

function showVictory() {
    showResult('victory');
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
    clearInterval(gameTimer);
    clearInterval(prepTimer);
    level = 1;
    score = 0;
    gameOver = false;
    canClick = false;
    gameStartAt = performance.now();
    lastDuration = 0;
    submitLocked = false;
    submitInFlight = false;
    document.getElementById('score-val').innerText = 0;
    document.getElementById('level-val').innerText = 1;
    setBoardInteraction(false);
    setBoardPhase('idle');
    startGame();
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
if (memorySettingsRoot) {
    memorySettingsRoot.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.hasAttribute('data-mp-name')) setMpNameError(event.target, '');
    });
    mpSettings = initMultiplayerSettings({
        root: memorySettingsRoot,
        onChange: () => {
            if (readyBtn) readyBtn.disabled = !canStartGame();
        },
    });
}

const leaderboardModal = document.getElementById('leaderboard-modal');
const leaderboardOpenBtn = document.getElementById('memory-leaderboard-btn');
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
    controls: document.getElementById('memory-view-controls'),
    toggle: document.getElementById('memory-view-settings'),
    panel: document.getElementById('memory-view-panel'),
    fullscreenButton: document.getElementById('memory-fullscreen'),
    fullscreenTarget: appRoot,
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

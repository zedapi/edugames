import { initFreeGamePage, initFreeGameResult, modalLayerIsOpen } from '../shared/page-ui';
import { initViewControls } from '../shared/view-controls';
import { bindPressFeedback } from '../../js/lib/press-feedback.js';
import { ignoreEarlyPresses } from '../../js/lib/result-window.js';
import { setSwitch } from '../../js/lib/settings-card.js';
import { createSetupSteps } from '../../js/lib/setup-steps.js';
import { normalizePlayerName, readSharedPlayerName as readStoredPlayerName, persistSharedPlayerName as persistPlayerName } from '../shared/player-name';
import { createRoundProgressReporter } from '../shared/round-progress';
import { createPlayTokenStore, usernameRefusal } from '../shared/play-token';
import { sendFreeGameRequest } from '../shared/round-request';
import { armGuestGate, flushGuestGate, gateRefusalError, gateRefusedRound } from '../shared/guest-gate-rail.js';
import { createStageLine, focusIfFree, noticeAside } from '../shared/stage.js';
import { createFlagQueue, pickAnswers } from './core.js';

const FREE_GAME_CONFIG = window.__FREE_GAME_CONFIG__ || {};
const LEADERBOARD_ENDPOINT = typeof LEADERBOARD_API !== 'undefined' && LEADERBOARD_API
    ? LEADERBOARD_API
    : String(FREE_GAME_CONFIG.leaderboardUrl || '');
const ROUND_ENDPOINT = String(FREE_GAME_CONFIG.roundUrl || '');
const CURRENT_USER_NAME = typeof CURRENT_USER !== 'undefined' ? CURRENT_USER : '';
const CSRF_VALUE = typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '';
const roundProgress = createRoundProgressReporter({
    endpoint: String(FREE_GAME_CONFIG.progressUrl || ''),
    csrfToken: () => playTokens.csrf,
});
const BAD_WORDS_ENDPOINT = String(FREE_GAME_CONFIG.badWordsUrl || '/api/free-games/bad-words');
const ASSET_BASE = String(FREE_GAME_CONFIG.assetBase || '');
const DATASET = Array.isArray(FREE_GAME_CONFIG.dataset) ? FREE_GAME_CONFIG.dataset : [];
const INITIAL_LEADERBOARD = FREE_GAME_CONFIG.initialLeaderboard && typeof FREE_GAME_CONFIG.initialLeaderboard === 'object'
    ? FREE_GAME_CONFIG.initialLeaderboard
    : null;
const QUESTION_COUNTS = Array.isArray(FREE_GAME_CONFIG.questionCounts) && FREE_GAME_CONFIG.questionCounts.length
    ? FREE_GAME_CONFIG.questionCounts.map((count) => Number(count)).filter((count) => count > 0)
    : [20, 30, 50, 200];
const STORAGE_KEY = 'edugames:free-games:flags:high-score';
const SOUND_KEY = 'edugames:free-games:flags:sound';
const COUNT_KEY = 'edugames:free-games:flags:count';
const QUESTION_TIME_SECONDS = 7;
const QUESTION_TIME_STEP_MS = 100;
const QUESTION_TIME_STEP = QUESTION_TIME_STEP_MS / 1000;
const RIGHT_REVEAL_MS = 900;
const WRONG_REVEAL_MS = 1600;
const PICTURE_WAIT_MS = 8000;
const PICTURE_WAIT_STEP_MS = 250;
const PICTURES_AHEAD = 2;
const STREAK_SHOWN_FROM = 2;
const OWN_OUTLINE = 'np';
const TEXT = Object.freeze({
    namePlaceholder: 'Enter your name',
    nameHint: 'Enter your name for the leaderboard.',
    nameForbidden: 'This name contains blocked words. Please choose another one.',
    leaderboardLoading: 'Loading...',
    leaderboardFailed: 'Could not load the leaderboard.',
    leaderboardAnonymous: 'Anonymous',
    leaderboardTop: 'Top 10',
    leaderboardQuestions: ':count questions',
    newRecord: 'You set a new record!',
    prompt: 'Which country does this flag belong to?',
    emptyDataset: 'The flag dataset is not available yet.',
    resultTitle: 'Round complete',
    resultPerfect: 'Perfect accuracy. You really know these flags.',
    resultGreat: 'Strong result. A few more rounds and this will feel effortless.',
    resultGood: 'Good pace. Keep repeating the countries that slowed you down.',
    resultRetry: 'Play again and push your score higher.',
    leaderboardSubtitle: 'Most correct answers with the fastest finish.',
    startFailed: 'Secure game start failed. Please reload and try again.',
    answerRight: 'Correct: :name',
    answerWrong: 'Wrong. The correct answer is :name',
    loadFailed: 'The flags did not load. Check your internet connection and start again.',
    devtoolsPaused: 'Developer tools detected. Game paused.',
    ...(FREE_GAME_CONFIG.i18n || {}),
});

const soundPath = (file) => ASSET_BASE ? `${ASSET_BASE}/sound/${file}` : `sound/${file}`;
const sounds = {
    intro: new Audio(soundPath('intro.mp3')),
    correct: new Audio(soundPath('puntos.mp3')),
    wrong: new Audio(soundPath('fallo.mp3')),
};

let resultUi = null;
let nameModalUi = null;
const playTokens = createPlayTokenStore({
    endpoint: String(FREE_GAME_CONFIG.playTokenUrl || ''),
    csrfToken: CSRF_VALUE,
    initial: typeof FLAGS_PLAY_TOKEN !== 'undefined' ? FLAGS_PLAY_TOKEN : '',
});
let flagsRoundToken = '';
let selectedCount = QUESTION_COUNTS[0] || 20;
let flagQueue = null;
let correctCount = 0;
let currentStreak = 0;
let bestStreak = 0;
let startedAt = 0;
let questionTimerId = 0;
let transitionTimerId = 0;
let pictureWaitId = 0;
let pictureRun = 0;
let questionTimeLeft = QUESTION_TIME_SECONDS;
let answerLocked = false;
let revealedAt = 0;
let stoppedAt = 0;
let keyboardAnswer = false;
let gameActive = false;
let startInFlight = false;
const submitsInFlight = new Set();
const serverRefusedNames = new Map();
let resultRoundOnScreen = '';
let devtoolsDetected = false;
let badWordsList = null;
let badWordsLoading = null;
let serverBest = null;
let soundEnabled = true;
let playerNameValue = '';
let pendingAutoStart = false;
let viewCard = null;
const picturesAhead = new Map();

const setupRoot = document.getElementById('flags-setup');
const countInputs = Array.from(document.querySelectorAll('input[name="flags-count"]'));
const readyBtn = document.getElementById('ready-btn');
const shell = document.getElementById('flags-shell');
const gameScreen = document.getElementById('game-screen');
const appRoot = document.querySelector('.free-game-app');
const introNotice = document.getElementById('flags-empty-state');
const setupSteps = createSetupSteps(setupRoot, { path: ['count'], alert: introNotice });
const playArea = document.getElementById('flags-play');
const stoppedArea = document.getElementById('flags-stopped');
const stoppedText = document.getElementById('flags-stopped-text');
const stoppedRestartBtn = document.getElementById('flags-stopped-restart');
const openSetupBtn = document.getElementById('flags-setup-btn');
const liveText = document.getElementById('flags-live');
const qNumber = document.getElementById('q-number');
const stageLine = createStageLine(document.getElementById('flags-line'), {
    fill: document.getElementById('timer-bar'),
    time: document.getElementById('timer-text'),
});
const streakBox = document.getElementById('flags-streak');
const streakVal = document.getElementById('streak-val');
const flagImage = document.getElementById('flag-image');
const flagPicture = document.getElementById('flags-picture');
const optionsWrap = document.getElementById('flag-options');
const correctDisplay = document.getElementById('correct-val');
const totalDisplay = document.getElementById('total-val');
const highScoreDisplay = document.getElementById('high-score-val');
const playerDisplayName = document.getElementById('player-display-name');
const editNameBtn = document.getElementById('edit-name-btn');
const nameInput = document.getElementById('player-name');
const playerNameHint = document.getElementById('player-name-hint');
const nameModal = document.getElementById('name-modal');
const nameSaveBtn = document.getElementById('name-modal-save-btn');
const leaderboardStatus = document.getElementById('leaderboard-status');
const leaderboardList = document.getElementById('leaderboard-list');
const leaderboardEmpty = document.getElementById('leaderboard-empty');
const soundToggleBtn = document.getElementById('sound-toggle-btn');
const resultRestartBtn = document.getElementById('result-restart-btn');
const nameModalCloseButtons = Array.from(document.querySelectorAll('[data-name-modal-close]'));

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

function safeJsonParse(raw) {
    if (!raw) {
        return null;
    }

    let text = String(raw).trim();

    if (text.charCodeAt(0) === 0xFEFF) {
        text = text.slice(1);
    }

    try {
        return JSON.parse(text);
    } catch (error) {
        return null;
    }
}

function generateResultToken() {
    try {
        if (window.crypto && window.crypto.getRandomValues) {
            const bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);

            return Array.from(bytes)
                .map((byte) => byte.toString(16).padStart(2, '0'))
                .join('');
        }
    } catch (error) {
        // Fall through to the string fallback.
    }

    return `${Date.now().toString(16)}${Math.random().toString(16).slice(2)}${Math.random().toString(16).slice(2)}`.slice(0, 64);
}

function stopSound(audio) {
    if (!audio) {
        return;
    }

    try {
        audio.pause();
        audio.currentTime = 0;
    } catch (error) {
        // Ignore playback shutdown errors.
    }
}

function stopAllSounds() {
    Object.values(sounds).forEach((audio) => stopSound(audio));
}

function playSound(audio) {
    if (!soundEnabled || !audio) {
        return;
    }

    try {
        audio.pause();
        audio.currentTime = 0;
        const promise = audio.play();

        if (promise && typeof promise.catch === 'function') {
            promise.catch(() => {});
        }
    } catch (error) {
        // Ignore playback errors.
    }
}

function restoreSoundPreference() {
    try {
        const stored = localStorage.getItem(SOUND_KEY);

        if (stored === '0') {
            soundEnabled = false;
        }
    } catch (error) {
        // Ignore storage failures.
    }
}

function toggleSound() {
    soundEnabled = !soundEnabled;

    try {
        localStorage.setItem(SOUND_KEY, soundEnabled ? '1' : '0');
    } catch (error) {
        // Ignore storage failures.
    }

    if (!soundEnabled) {
        stopAllSounds();
    }

    setSwitch(soundToggleBtn, soundEnabled);
}

function normalizeForFilter(value) {
    const raw = String(value || '').toLowerCase();
    const spaced = raw.replace(/[^\p{L}\p{N}]+/gu, ' ').replace(/\s+/g, ' ').trim();

    if (!spaced) {
        return {
            spaced: '',
            compact: '',
            tokens: [],
        };
    }

    return {
        spaced,
        compact: spaced.replace(/ /g, ''),
        tokens: spaced.split(' '),
    };
}

function extractBadWords(payload) {
    if (!Array.isArray(payload)) {
        return [];
    }

    return payload
        .map((entry) => {
            if (entry && typeof entry === 'object') {
                return String(entry.word || '');
            }

            return String(entry || '');
        })
        .map((word) => word.trim())
        .filter(Boolean);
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
        credentials: 'same-origin',
    })
        .then((response) => (response.ok ? response.json() : null))
        .then((payload) => {
            badWordsList = extractBadWords(payload);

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
    if (!Array.isArray(badWordsList) || badWordsList.length === 0) {
        return false;
    }

    const normalized = normalizeForFilter(name);

    if (!normalized.compact) {
        return false;
    }

    for (const word of badWordsList) {
        const bad = normalizeForFilter(word);

        if (!bad.compact) {
            continue;
        }

        if (bad.compact.length <= 2) {
            if (normalized.tokens.includes(bad.compact)) {
                return true;
            }

            continue;
        }

        if (normalized.compact.includes(bad.compact) || (bad.spaced && normalized.spaced.includes(bad.spaced))) {
            return true;
        }
    }

    return false;
}

function getPlayerName() {
    return playerNameValue;
}

function draftPlayerName() {
    return nameInput ? nameInput.value.trim() : playerNameValue;
}

function updatePlayerDisplay() {
    if (!playerDisplayName) {
        return;
    }

    playerDisplayName.textContent = playerNameValue || tr('namePlaceholder', 'Enter your name');
    playerDisplayName.classList.toggle('is-placeholder', playerNameValue === '');
}

function setCommittedPlayerName(name, { persist = true } = {}) {
    playerNameValue = String(name || '').trim();

    if (persist) {
        persistPlayerName(playerNameValue);
    }

    if (nameInput) {
        nameInput.value = playerNameValue;
    }

    updatePlayerDisplay();
}

function getIdentityName() {
    const direct = playerNameValue;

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

function clearNameHint() {
    if (!playerNameHint) {
        return;
    }

    playerNameHint.textContent = tr('nameHint', 'Enter your name for the leaderboard.');
    playerNameHint.classList.remove('error');
    nameInput?.removeAttribute('aria-invalid');
}

function showNameRequired() {
    if (!playerNameHint) {
        return;
    }

    playerNameHint.textContent = tr('nameHint', 'Enter your name for the leaderboard.');
    playerNameHint.classList.add('error');
    nameInput?.setAttribute('aria-invalid', 'true');
}

function nameRefusalText(name = '') {
    const refusal = serverRefusedNames.get(name) || (name && !normalizePlayerName(name) ? 'invalid' : 'forbidden');

    return refusal === 'invalid'
        ? tr('nameInvalid', 'Use letters or numbers in your name.')
        : tr('nameForbidden', 'This name contains blocked words. Please choose another one.');
}

function showNameForbidden(name = '') {
    if (!playerNameHint) {
        return;
    }

    playerNameHint.textContent = nameRefusalText(name);
    playerNameHint.classList.add('error');
    nameInput?.setAttribute('aria-invalid', 'true');
}

function updateNameState(rawValue) {
    const value = String(rawValue || '').trim();

    if (!value) {
        clearNameHint();
        return false;
    }

    if (!normalizePlayerName(value) || serverRefusedNames.has(value) || containsBadWord(value)) {
        showNameForbidden(value);
        return false;
    }

    clearNameHint();
    return true;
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
    setCommittedPlayerName(nextName);
    closeNameModal({ clearPending: false });

    if (changed) {
        loadLeaderboard();
    }

    if (pendingAutoStart) {
        pendingAutoStart = false;
        startGame();
    }

    return true;
}

function localBest() {
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        const parsed = raw ? JSON.parse(raw) : null;

        if (!parsed || typeof parsed !== 'object') {
            return null;
        }

        return {
            score: Number(parsed.score || 0),
            level: Number(parsed.level || 0),
            time: Number(parsed.time || 0),
        };
    } catch (error) {
        return null;
    }
}

function saveLocalBest(entry) {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(entry));
    } catch (error) {
        // Ignore storage failures.
    }
}

function isBetterResult(next, current) {
    if (!current) {
        return true;
    }

    return next.score > current.score || (next.score === current.score && next.time < current.time);
}

function bestEntry() {
    const local = localBest();

    if (!serverBest) {
        return local;
    }

    return isBetterResult(serverBest, local) ? serverBest : local;
}

function bestLabel(entry) {
    if (!entry || !entry.level) {
        return '0/0';
    }

    return `${entry.score}/${entry.level}`;
}

function recordFact() {
    const best = bestEntry();

    return best?.score ? bestLabel(best) : null;
}

function updateBestDisplay() {
    if (highScoreDisplay) {
        highScoreDisplay.textContent = bestLabel(bestEntry());
    }

    resultUi?.update({ facts: { record: recordFact() } });
}

function leaderboardMeta(entry) {
    const totalText = formatText(tr('leaderboardQuestions', ':count questions'), {
        count: entry.level || 0,
    });

    return `${entry.score}/${entry.level} \u2022 ${totalText} \u2022 ${formatText(tr('secondsFormat', ':count s'), { count: entry.time })}`;
}

function renderLeaderboard(items) {
    if (!leaderboardList || !leaderboardEmpty) {
        return;
    }

    leaderboardList.innerHTML = '';
    const rows = Array.isArray(items) ? items : [];
    leaderboardEmpty.classList.toggle('hidden', rows.length > 0);

    if (rows.length === 0) {
        return;
    }

    rows.forEach((entry, index) => {
        const rank = Number(entry.rank || index + 1);
        const rankClass = rank === 1 ? 'gold' : rank === 2 ? 'silver' : rank === 3 ? 'bronze' : '';
        const rankIcon = rank <= 3 ? 'rank-top' : 'rank-plain';
        const row = document.createElement('div');
        row.className = 'leaderboard-item';
        row.innerHTML = `
            <div class="leaderboard-left">
                <div class="leaderboard-rank ${rankClass}">
                    <span>${rank}</span>
                </div>
                <div>
                    <div class="leaderboard-name"></div>
                    <div class="leaderboard-meta">${leaderboardMeta(entry)}</div>
                </div>
            </div>
            <div class="leaderboard-score">
                <div class="count">${entry.score}/${entry.level}</div>
                <div class="time">${formatText(tr('secondsFormat', ':count s'), { count: entry.time || 0 })}</div>
            </div>
        `;
        const rankEl = row.querySelector('.leaderboard-rank');
        const rankIconNode = iconNode(rankIcon);
        if (rankEl && rankIconNode) {
            rankEl.prepend(rankIconNode);
        }
        const nameEl = row.querySelector('.leaderboard-name');
        if (nameEl) {
            nameEl.textContent = entry.username || tr('leaderboardAnonymous', 'Anonymous');
        }
        leaderboardList.appendChild(row);
    });
}

function buildLeaderboardUrl() {
    const url = new URL(LEADERBOARD_ENDPOINT, window.location.origin);
    const name = getIdentityName();

    if (name && !containsBadWord(name)) {
        url.searchParams.set('username', name);
    }

    return url.toString();
}

function loadLeaderboard() {
    if (!LEADERBOARD_ENDPOINT || !leaderboardStatus) {
        return;
    }

    leaderboardStatus.textContent = tr('leaderboardLoading', 'Loading...');

    fetch(buildLeaderboardUrl(), {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': CSRF_VALUE,
        },
    })
        .then((response) => {
            if (!response.ok) {
                throw new Error('leaderboard');
            }

            return response.text();
        })
        .then((raw) => {
            const payload = safeJsonParse(raw);

            if (!payload) {
                throw new Error('leaderboard');
            }

            leaderboardStatus.textContent = '';
            renderLeaderboard(payload.rankings || []);
            serverBest = payload.personal_best || null;
            updateBestDisplay();
        })
        .catch(() => {
            leaderboardStatus.textContent = tr('leaderboardFailed', 'Could not load the leaderboard.');

            if (leaderboardEmpty) {
                leaderboardEmpty.classList.remove('hidden');
            }
        });
}

function applyLeaderboardSnapshot(snapshot) {
    if (!snapshot || typeof snapshot !== 'object') {
        return false;
    }

    if (leaderboardStatus) {
        leaderboardStatus.textContent = '';
    }

    renderLeaderboard(snapshot.rankings || []);
    serverBest = snapshot.personal_best || null;
    updateBestDisplay();

    return true;
}

function setSelectedCount(nextCount) {
    selectedCount = QUESTION_COUNTS.includes(Number(nextCount))
        ? Number(nextCount)
        : (QUESTION_COUNTS[0] || 20);

    if (totalDisplay) {
        totalDisplay.textContent = String(selectedCount);
    }

    countInputs.forEach((input) => {
        input.checked = Number(input.value) === selectedCount;
    });

    updateLiveStats();
}

function readStoredCount() {
    try {
        return Number(localStorage.getItem(COUNT_KEY));
    } catch (error) {
        return 0;
    }
}

function storeCount() {
    try {
        localStorage.setItem(COUNT_KEY, String(selectedCount));
    } catch (error) {
        return;
    }
}

function currentDuration() {
    if (!startedAt) {
        return 0;
    }

    return Math.max(1, Math.round((Date.now() - startedAt) / 1000));
}

function clearTransitionTimer() {
    if (!transitionTimerId) {
        return;
    }

    window.clearTimeout(transitionTimerId);
    transitionTimerId = 0;
}

function stopQuestionTimer() {
    if (!questionTimerId) {
        return;
    }

    window.clearInterval(questionTimerId);
    questionTimerId = 0;
}

function updateTimerVisuals() {
    stageLine.show(questionTimeLeft, QUESTION_TIME_SECONDS);
}

function updateLiveStats() {
    if (correctDisplay) {
        correctDisplay.textContent = String(correctCount);
    }

    if (qNumber) {
        qNumber.textContent = `${flagQueue?.number ?? 1} / ${selectedCount}`;
    }

    if (streakVal) {
        streakVal.textContent = String(currentStreak);
    }

    if (streakBox) {
        streakBox.hidden = currentStreak < STREAK_SHOWN_FROM;
    }
}

function stopPictureWait() {
    window.clearInterval(pictureWaitId);
    pictureWaitId = 0;
}

function clearPicture() {
    stopPictureWait();
    pictureRun += 1;
    flagPicture.dataset.state = 'waiting';
    flagImage.removeAttribute('src');
    flagImage.alt = tr('prompt', 'Which country does this flag belong to?');
}

function fetchPicturesAhead() {
    flagQueue.next(PICTURES_AHEAD).forEach(({ image }) => {
        if (picturesAhead.has(image)) {
            return;
        }

        const picture = document.createElement('img');
        picture.fetchPriority = 'low';
        picture.onerror = () => picturesAhead.delete(image);
        picture.src = image;
        picturesAhead.set(image, picture);
    });
}

function showPicture(question) {
    clearPicture();
    const run = pictureRun;
    let waited = 0;

    flagImage.src = String(question.image);
    pictureWaitId = window.setInterval(() => {
        if (document.hidden) {
            return;
        }

        waited += PICTURE_WAIT_STEP_MS;

        if (waited >= PICTURE_WAIT_MS) {
            failPicture(run);
        }
    }, PICTURE_WAIT_STEP_MS);

    flagImage.decode().then(() => revealPicture(run, question), () => failPicture(run));
    fetchPicturesAhead();
}

function revealPicture(run, question) {
    if (run !== pictureRun) {
        return;
    }

    stopPictureWait();
    flagQueue.shown();
    flagImage.style.setProperty('--flag-ratio', String(flagImage.naturalWidth / flagImage.naturalHeight));
    flagImage.classList.toggle('is-own-outline', question.code === OWN_OUTLINE);
    flagPicture.dataset.state = 'shown';

    window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
        if (run === pictureRun) {
            openAnswers();
        }
    }));
}

function failPicture(run) {
    if (run !== pictureRun || !gameActive) {
        return;
    }

    picturesAhead.delete(flagQueue.current.image);
    clearPicture();
    const outcome = flagQueue.fail();

    if (outcome === 'stopped') {
        stopRound();
        return;
    }

    if (outcome === 'unanswered') {
        currentStreak = 0;
    }

    renderQuestion();
}

function stopRound() {
    gameActive = false;
    openSetupBtn.hidden = false;
    flagsRoundToken = '';
    stopAllSounds();
    playArea.hidden = true;
    stoppedArea.hidden = false;
    stoppedText.textContent = tr('loadFailed', 'The flags did not load. Check your internet connection and start again.');
    stoppedAt = performance.now();
    stoppedRestartBtn.focus();
    flushGuestGate();
}

function answerButtons() {
    return Array.from(optionsWrap?.querySelectorAll('.flag-option') || []);
}

function answerMark(position) {
    const mark = document.createElement('span');
    const number = document.createElement('span');

    mark.className = 'flag-option__mark';
    mark.setAttribute('aria-hidden', 'true');
    number.textContent = String(position);
    mark.append(number, ...['answer-right', 'answer-wrong'].map(iconNode).filter(Boolean));

    return mark;
}

function renderAnswers(question) {
    optionsWrap.replaceChildren(...pickAnswers(question, DATASET).map((option, index) => {
        const button = document.createElement('button');
        const name = document.createElement('span');

        button.type = 'button';
        button.className = 'flag-option';
        button.disabled = true;
        button.dataset.optionCode = option.code;
        button.setAttribute('aria-keyshortcuts', String(index + 1));
        name.className = 'flag-option__name';
        name.textContent = option.name;
        button.append(answerMark(index + 1), name);
        button.addEventListener('click', () => handleAnswer(button, option.code === question.code));

        return button;
    }));
}

function openAnswers() {
    const buttons = answerButtons();

    buttons.forEach((button) => {
        button.disabled = false;
    });
    optionsWrap.dataset.state = 'open';
    optionsWrap.removeAttribute('aria-busy');
    answerLocked = false;
    startQuestionTimer();

    if (keyboardAnswer) {
        buttons[0]?.focus({ preventScroll: true });
    }
}

function revealAnswer(question, right) {
    answerLocked = true;
    revealedAt = performance.now();
    keyboardAnswer = Boolean(optionsWrap.querySelector(':focus-visible'));
    stopQuestionTimer();
    optionsWrap.dataset.state = 'revealed';
    answerButtons().forEach((button) => {
        button.disabled = true;

        if (button.dataset.optionCode === question.code) {
            button.classList.add('is-correct');
        }
    });
    flagImage.alt = question.name;
    liveText.textContent = formatText(right ? tr('answerRight', 'Correct: :name') : tr('answerWrong', 'Wrong. The correct answer is :name'), { name: question.name });
    updateLiveStats();
    playSound(right ? sounds.correct : sounds.wrong);
    clearTransitionTimer();
    transitionTimerId = window.setTimeout(advanceToNextQuestion, right ? RIGHT_REVEAL_MS : WRONG_REVEAL_MS);
}

function advanceToNextQuestion() {
    clearTransitionTimer();
    picturesAhead.delete(flagQueue.current.image);
    flagQueue.pass();
    renderQuestion();
}

function hurryOn() {
    if (gameActive && transitionTimerId && performance.now() - revealedAt >= RIGHT_REVEAL_MS) {
        advanceToNextQuestion();
    }
}

function startQuestionTimer() {
    stopQuestionTimer();
    questionTimerId = window.setInterval(() => {
        questionTimeLeft = Math.max(0, questionTimeLeft - QUESTION_TIME_STEP);
        updateTimerVisuals();

        if (questionTimeLeft <= 0) {
            currentStreak = 0;
            revealAnswer(flagQueue.current, false);
        }
    }, QUESTION_TIME_STEP_MS);
}

function renderQuestion() {
    const question = flagQueue.current;

    if (!question) {
        finishGame();
        return;
    }

    answerLocked = true;
    questionTimeLeft = QUESTION_TIME_SECONDS;
    liveText.textContent = '';
    optionsWrap.dataset.state = 'waiting';
    optionsWrap.setAttribute('aria-busy', 'true');
    updateLiveStats();
    updateTimerVisuals();
    renderAnswers(question);
    showPicture(question);
}

function handleAnswer(button, isCorrect) {
    if (!gameActive || answerLocked) {
        return;
    }

    if (isCorrect) {
        correctCount += 1;
        roundProgress.report(flagsRoundToken, correctCount);
        currentStreak += 1;
        bestStreak = Math.max(bestStreak, currentStreak);
    } else {
        currentStreak = 0;
        button.classList.add('is-wrong');
    }

    revealAnswer(flagQueue.current, isCorrect);
}

function layerIsOpen() {
    return modalLayerIsOpen() || viewCard.isOpen || resultUi.isOpen || document.body.classList.contains('guest-gate-open');
}

function answerPosition(event) {
    return Number(/^[1-4]$/.exec(event.key)?.[0] ?? /^(?:Digit|Numpad)([1-4])$/.exec(event.code)?.[1] ?? 0);
}

function pressKey(event) {
    if (!gameActive || event.repeat || event.ctrlKey || event.altKey || event.metaKey || layerIsOpen()) {
        return;
    }

    const position = answerPosition(event);

    if (position) {
        answerButtons()[position - 1]?.click();
    }

    const elsewhere = event.target.closest?.('a, button');

    if (position || (['Enter', ' ', 'ArrowRight'].includes(event.key) && (!elsewhere || gameScreen.contains(elsewhere)))) {
        hurryOn();
    }
}

function setGameVisibility(active) {
    gameScreen.hidden = !active;
    playArea.hidden = false;
    stoppedArea.hidden = true;
    openSetupBtn.hidden = true;
    noticeAside(active);

    if (appRoot) {
        appRoot.dataset.screen = active ? 'play' : 'settings';
    }
}

function setStartBusy(busy) {
    [readyBtn, stoppedRestartBtn, resultRestartBtn].forEach((button) => {
        if (busy) {
            button?.setAttribute('aria-busy', 'true');
        } else {
            button?.removeAttribute('aria-busy');
        }
    });
}

function resetRoundState() {
    stopQuestionTimer();
    clearTransitionTimer();
    clearPicture();
    stopAllSounds();
    answerLocked = false;
    keyboardAnswer = false;
    gameActive = false;
    startInFlight = false;
    startedAt = 0;
    flagQueue = null;
    picturesAhead.clear();
    correctCount = 0;
    currentStreak = 0;
    bestStreak = 0;
    questionTimeLeft = QUESTION_TIME_SECONDS;
    optionsWrap?.replaceChildren();
    updateLiveStats();
    updateTimerVisuals();
}

function showIntroState({ focus = false, message = '' } = {}) {
    resetRoundState();
    setGameVisibility(false);
    updateBestDisplay();
    resultUi?.close();
    setupSteps.go('count', { focus });

    if (DATASET.length < selectedCount) {
        setupSteps.refuse(tr('emptyDataset', 'The flag dataset is not available yet.'));
    } else {
        setupSteps.say(message);
    }
}

function setupSecurityMeasures() {
    document.addEventListener('edugames:security-violation', (event) => {
        onDevToolsDetected(event.detail?.reason || 'global');
    });

    document.addEventListener('contextmenu', (event) => event.preventDefault());
    document.addEventListener('keydown', (event) => {
        const key = String(event.key || '').toLowerCase();
        const isF12 = event.key === 'F12';
        const isInspectCombo = event.ctrlKey && event.shiftKey && ['i', 'j', 'c'].includes(key);
        const isViewSource = event.ctrlKey && ['u', 's'].includes(key);

        if (isF12 || isInspectCombo || isViewSource) {
            event.preventDefault();
            event.stopPropagation();
            onDevToolsDetected('shortcut');
            return false;
        }
    }, true);
}

function onDevToolsDetected(reason = 'unknown') {
    if (devtoolsDetected) {
        return;
    }

    devtoolsDetected = true;
    const message = tr('devtoolsPaused', 'Developer tools detected. Game paused.');
    showIntroState({ message });

    try {
        alert(message);
    } catch (error) {}

    setTimeout(() => {
        devtoolsDetected = false;
    }, 1500);
}

function resultMessage(result, accuracy) {
    if (result.score === result.level) {
        return tr('resultPerfect', 'Perfect accuracy. You really know these flags.');
    }

    if (accuracy >= 80) {
        return tr('resultGreat', 'Strong result. A few more rounds and this will feel effortless.');
    }

    if (accuracy >= 50) {
        return tr('resultGood', 'Good pace. Keep repeating the countries that slowed you down.');
    }

    return tr('resultRetry', 'Play again and push your score higher.');
}

function resultTone(result, accuracy) {
    if (result.score === 0) {
        return 'lost';
    }

    return accuracy >= 50 ? 'won' : 'finished';
}

function finishGame() {
    stopQuestionTimer();
    clearTransitionTimer();
    stopSound(sounds.intro);
    gameActive = false;
    openSetupBtn.hidden = false;
    noticeAside(false);
    showResultFor(flagsRoundToken);
    flushGuestGate();

    const result = {
        score: correctCount,
        level: selectedCount,
        time: currentDuration(),
        streak: bestStreak,
    };
    const previousBest = bestEntry();
    const isNewRecord = isBetterResult(result, previousBest);

    if (isNewRecord) {
        saveLocalBest(result);
    }

    updateBestDisplay();

    const accuracy = result.level > 0 ? Math.round((result.score / result.level) * 100) : 0;

    resultUi?.open({
        tone: resultTone(result, accuracy),
        title: tr('resultTitle', 'Round complete'),
        message: resultMessage(result, accuracy),
        score: `${result.score}/${result.level}`,
        facts: {
            time: formatText(tr('secondsFormat', ':count s'), { count: result.time }),
            record: recordFact(),
            streak: result.streak,
        },
        badge: null,
    });

    if (result.score > 0) {
        submitScore(result, isNewRecord);
    } else {
        flagsRoundToken = '';
    }
}

async function startServerRound() {
    const { response, data } = await sendFreeGameRequest({
        url: ROUND_ENDPOINT,
        playTokens,
        fields: () => ({
            level: selectedCount,
            username: getPlayerName(),
        }),
    });

    if (gateRefusedRound(response, data)) {
        throw gateRefusalError();
    }

    if (!response?.ok || !data?.ok || !data?.round_token) {
        const error = new Error(String(tr('startFailed', 'Secure game start failed. Please reload and try again.')));
        error.nameRefused = usernameRefusal(response?.status, data);
        throw error;
    }

    flagsRoundToken = String(data.round_token || '');
    armGuestGate(data);
    roundProgress.reset();

    if (data.username) {
        setCommittedPlayerName(String(data.username));
    }
}

async function startGame() {
    if (startInFlight || gameActive) {
        return;
    }

    setupSteps.say();
    const playerName = getPlayerName();

    if (!playerName) {
        showNameRequired();
        pendingAutoStart = true;
        openNameModal();
        return;
    }

    if (!updateNameState(playerName)) {
        pendingAutoStart = true;
        openNameModal();
        return;
    }

    if (DATASET.length < selectedCount) {
        showIntroState();
        return;
    }

    startInFlight = true;
    setStartBusy(true);

    showResultFor('');

    try {
        await startServerRound();
    } catch (error) {
        startInFlight = false;
        setStartBusy(false);

        if (!gameScreen.hidden) {
            showIntroState();
        }

        if (error?.nameRefused) {
            serverRefusedNames.set(playerName, error.nameRefused);
            showNameForbidden(playerName);
            pendingAutoStart = true;
            openNameModal();
            return;
        }

        if (!error?.guestGate) {
            setupSteps.say(error instanceof Error ? error.message : tr('startFailed', 'Secure game start failed. Please reload and try again.'));
            focusIfFree(readyBtn, shell);
        }

        return;
    }

    clearNameHint();
    playSound(sounds.intro);

    flagQueue = createFlagQueue(DATASET, selectedCount);
    correctCount = 0;
    currentStreak = 0;
    bestStreak = 0;
    startedAt = Date.now();
    gameActive = true;
    keyboardAnswer = false;
    startInFlight = false;
    setStartBusy(false);
    storeCount();

    resultUi?.close();
    setGameVisibility(true);
    shell?.focus({ preventScroll: true });
    pendingAutoStart = false;
    renderQuestion();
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
}

function showResultFor(roundToken) {
    resultRoundOnScreen = String(roundToken || '');
    clearScoreSaveNotice();
}

async function submitScore(result, isNewRecord = false) {
    const roundToken = flagsRoundToken;

    if (!LEADERBOARD_ENDPOINT || !roundToken || submitsInFlight.has(roundToken)) {
        return;
    }

    const name = getPlayerName();
    const payload = {
        username: name,
        level: result.level,
        score: result.score,
        duration: result.time,
        round_token: roundToken,
        result_token: generateResultToken(),
    };

    submitsInFlight.add(roundToken);

    try {
        await roundProgress.flush(roundToken);

        const { response, data } = await sendFreeGameRequest({
            url: LEADERBOARD_ENDPOINT,
            playTokens,
            fields: () => payload,
        });

        if (!response?.ok || !data?.ok) {
            const refusal = usernameRefusal(response?.status, data);
            if (refusal) {
                serverRefusedNames.set(name, refusal);
                showNameForbidden(name);
            }

            showScoreSaveNotice(roundToken, refusal ? nameRefusalText(name) : '');
            return;
        }

        if (data.personal_best) {
            serverBest = data.personal_best;
            updateBestDisplay();
        }

        if (roundToken === resultRoundOnScreen && isNewRecord && data.updated === true) {
            resultUi?.update({ badge: tr('newRecord', 'You set a new record!') });
        }

        renderLeaderboard(data.rankings || []);
    } catch (e) {
        showScoreSaveNotice(roundToken);
    } finally {
        if (flagsRoundToken === roundToken) {
            flagsRoundToken = '';
        }

        submitsInFlight.delete(roundToken);
    }
}

function openSetup() {
    if (startInFlight || gameActive) {
        return;
    }

    viewCard.setOpen(false);
    showIntroState({ focus: true });
}

function initIdentity() {
    const initialName = readStoredPlayerName() || (CURRENT_USER_NAME && CURRENT_USER_NAME.trim() !== ''
        ? CURRENT_USER_NAME.trim()
        : '');

    if (initialName) {
        setCommittedPlayerName(initialName);
    } else {
        updatePlayerDisplay();
    }

    nameInput?.addEventListener('input', () => {
        updateNameState(nameInput.value);
    });
}

function bindEvents() {
    countInputs.forEach((input) => {
        input.addEventListener('change', () => {
            if (startInFlight) {
                setSelectedCount(selectedCount);
                return;
            }

            setSelectedCount(Number(input.value));
            setupSteps.refuse(DATASET.length < selectedCount ? tr('emptyDataset', 'The flag dataset is not available yet.') : '');
        });
    });
    readyBtn?.addEventListener('click', startGame);
    ignoreEarlyPresses(stoppedArea, () => performance.now() - stoppedAt);
    stoppedRestartBtn?.addEventListener('click', startGame);
    gameScreen.addEventListener('click', hurryOn);
    optionsWrap.addEventListener('keydown', (event) => {
        if (event.repeat && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
        }
    });
    document.addEventListener('keydown', pressKey);

    editNameBtn?.addEventListener('click', () => openNameModal());
    nameSaveBtn?.addEventListener('click', savePlayerName);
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
    soundToggleBtn?.addEventListener('click', toggleSound);
    resultRestartBtn?.addEventListener('click', startGame);
    openSetupBtn.addEventListener('click', openSetup);
}

function init() {
    nameModalUi = initFreeGamePage({
        rootSelector: null,
        modalSelector: '#name-modal',
        lockBody: true,
        onCloseRequest: () => closeNameModal(),
    });
    const leaderboardModal = document.getElementById('leaderboard-modal');
    const leaderboardModalUi = initFreeGamePage({
        rootSelector: null,
        modalSelector: '#leaderboard-modal',
        lockBody: true,
        onCloseRequest: () => leaderboardModalUi.closeModal(),
    });
    document.getElementById('flags-leaderboard-btn')?.addEventListener('click', () => {
        if (!leaderboardModal) return;
        viewCard.setOpen(false);
        leaderboardModalUi.openModal();
        loadLeaderboard();
    });
    document.getElementById('result-leaderboard-btn')?.addEventListener('click', () => {
        if (!leaderboardModal) return;
        leaderboardModalUi.openModal();
        loadLeaderboard();
    });
    viewCard = initViewControls({
        controls: document.getElementById('flags-view-controls'),
        toggle: document.getElementById('flags-view-settings'),
        panel: document.getElementById('flags-view-panel'),
        fullscreenButton: document.getElementById('flags-fullscreen'),
        fullscreenTarget: appRoot,
    });
    resultUi = initFreeGameResult(document.getElementById('resultWindow'), viewCard);
    bindPressFeedback(optionsWrap, '.flag-option');

    restoreSoundPreference();
    setSwitch(soundToggleBtn, soundEnabled);
    initIdentity();
    bindEvents();
    updateNameState(getPlayerName());
    setSelectedCount(readStoredCount());
    updateBestDisplay();
    if (!applyLeaderboardSnapshot(INITIAL_LEADERBOARD)) {
        loadLeaderboard();
    }
    showIntroState();

    if (FREE_GAME_CONFIG.securityEnabled === true) {
        setupSecurityMeasures();
    }
}

init();

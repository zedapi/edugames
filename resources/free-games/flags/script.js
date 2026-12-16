import { initFreeGamePage } from '../shared/page-ui';
import { initViewControls } from '../shared/view-controls';
import { normalizePlayerName, readSharedPlayerName as readStoredPlayerName, persistSharedPlayerName as persistPlayerName } from '../shared/player-name';
import { createRoundProgressReporter } from '../shared/round-progress';
import { createPlayTokenStore, usernameRefusal } from '../shared/play-token';
import { sendFreeGameRequest } from '../shared/round-request';
import { armGuestGate, flushGuestGate, gateRefusalError, gateRefusedRound } from '../shared/guest-gate-rail.js';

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
const QUESTION_TIME_SECONDS = 7;
const QUESTION_TIME_STEP_MS = 100;
const QUESTION_TIME_STEP = QUESTION_TIME_STEP_MS / 1000;
const ANSWER_REVEAL_DELAY_MS = 900;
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
    pickerLabel: 'Choose the number of questions',
    readyText: 'Pick a set and start the round.',
    emptyDataset: 'The flag dataset is not available yet.',
    resultTitle: 'Round complete',
    resultPerfect: 'Perfect accuracy. You really know these flags.',
    resultGreat: 'Strong result. A few more rounds and this will feel effortless.',
    resultGood: 'Good pace. Keep repeating the countries that slowed you down.',
    resultRetry: 'Play again and push your score higher.',
    correct: 'Correct',
    total: 'Questions',
    elapsed: 'Time',
    best: 'Best',
    streak: 'Streak',
    leaderboardSubtitle: 'Most correct answers with the fastest finish.',
    resultScore: ':correct / :total correct',
    questionStatus: 'Question :current of :total',
    soundOn: 'Sound on',
    soundOff: 'Sound off',
    startFailed: 'Secure game start failed. Please reload and try again.',
    imageFallback: 'Flag unavailable',
    devtoolsPaused: 'Developer tools detected. Game paused.',
    ...(FREE_GAME_CONFIG.i18n || {}),
});

const soundPath = (file) => ASSET_BASE ? `${ASSET_BASE}/sound/${file}` : `sound/${file}`;
const sounds = {
    intro: new Audio(soundPath('intro.mp3')),
    correct: new Audio(soundPath('puntos.mp3')),
    wrong: new Audio(soundPath('fallo.mp3')),
};

let pageUi = null;
let nameModalUi = null;
const playTokens = createPlayTokenStore({
    endpoint: String(FREE_GAME_CONFIG.playTokenUrl || ''),
    csrfToken: CSRF_VALUE,
    initial: typeof FLAGS_PLAY_TOKEN !== 'undefined' ? FLAGS_PLAY_TOKEN : '',
});
let flagsRoundToken = '';
let selectedCount = QUESTION_COUNTS[0] || 20;
let gameQuestions = [];
let currentIndex = 0;
let correctCount = 0;
let currentStreak = 0;
let bestStreak = 0;
let startedAt = 0;
let questionTimerId = 0;
let transitionTimerId = 0;
let questionTimeLeft = QUESTION_TIME_SECONDS;
let answerLocked = false;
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

const countButtons = Array.from(document.querySelectorAll('[data-question-count]'));
const introScreen = document.getElementById('intro-screen');
const gameScreen = document.getElementById('game-screen');
const appRoot = document.querySelector('.free-game-app');
const introNotice = document.getElementById('flags-empty-state');
const qNumber = document.getElementById('q-number');
const timerDisplay = document.getElementById('timer-display');
const timerText = document.getElementById('timer-text');
const timerBar = document.getElementById('timer-bar');
const progressBar = document.getElementById('progress-bar');
const streakVal = document.getElementById('streak-val');
const flagImage = document.getElementById('flag-image');
const flagFallback = document.getElementById('flag-fallback');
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
const soundToggleLabel = document.getElementById('sound-toggle-label');
const modal = document.getElementById('modal');
const modalCard = modal?.querySelector('.modal-card');
const resultIcon = document.getElementById('result-icon');
const resultTitle = document.getElementById('result-title');
const resultPercent = document.getElementById('result-percent');
const resultMotivation = document.getElementById('result-motivation');
const finalScore = document.getElementById('final-score');
const finalTotal = document.getElementById('final-total');
const finalTime = document.getElementById('final-time');
const finalBest = document.getElementById('final-best');
const finalStreak = document.getElementById('final-streak');
const newRecordText = document.getElementById('new-record-text');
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

function shuffle(items) {
    const next = [...items];

    for (let index = next.length - 1; index > 0; index -= 1) {
        const swapIndex = Math.floor(Math.random() * (index + 1));
        [next[index], next[swapIndex]] = [next[swapIndex], next[index]];
    }

    return next;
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

function updateSoundButton() {
    if (!soundToggleBtn || !soundToggleLabel) {
        return;
    }

    const label = soundEnabled ? tr('soundOn', 'Sound on') : tr('soundOff', 'Sound off');

    soundToggleBtn.classList.toggle('is-muted', !soundEnabled);
    soundToggleBtn.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
    soundToggleBtn.setAttribute('aria-label', label);
    soundToggleLabel.textContent = label;

    const currentIcon = soundToggleBtn.querySelector('[data-sound-icon]');
    const nextIcon = iconNode(soundEnabled ? 'sound-on' : 'sound-off');
    if (currentIcon && nextIcon) {
        nextIcon.setAttribute('data-sound-icon', '');
        currentIcon.replaceWith(nextIcon);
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

    updateSoundButton();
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

function canStartGame() {
    const name = playerNameValue;

    return Boolean(normalizePlayerName(name)) && !serverRefusedNames.has(name) && !containsBadWord(name) && DATASET.length >= selectedCount;
}

function setIntroNotice(message = '') {
    if (!introNotice) {
        return;
    }

    const next = String(message || '').trim();
    introNotice.textContent = next;
    introNotice.hidden = next === '';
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

function updateBestDisplay() {
    if (highScoreDisplay) {
        highScoreDisplay.textContent = bestLabel(bestEntry());
    }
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

    countButtons.forEach((button) => {
        const active = Number(button.dataset.questionCount) === selectedCount;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
    });

    updateLiveStats();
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
    if (timerText) {
        timerText.textContent = String(Math.max(0, Math.ceil(questionTimeLeft)));
    }

    if (timerBar) {
        const percent = Math.max(0, Math.min(100, (questionTimeLeft / QUESTION_TIME_SECONDS) * 100));
        timerBar.style.width = `${percent}%`;
        timerBar.classList.toggle('is-warning', questionTimeLeft <= 4 && questionTimeLeft > 2);
        timerBar.classList.toggle('is-danger', questionTimeLeft <= 2);
    }

    if (timerDisplay) {
        timerDisplay.classList.toggle('is-warning', questionTimeLeft <= 4 && questionTimeLeft > 2);
        timerDisplay.classList.toggle('is-danger', questionTimeLeft <= 2);
    }
}

function updateLiveStats() {
    if (correctDisplay) {
        correctDisplay.textContent = String(correctCount);
    }

    if (qNumber) {
        qNumber.textContent = formatText(tr('questionStatus', 'Question :current of :total'), {
            current: Math.min(currentIndex + 1, selectedCount),
            total: selectedCount,
        });
    }

    if (streakVal) {
        streakVal.textContent = String(currentStreak);
    }

    if (progressBar) {
        const percent = selectedCount > 0
            ? Math.max(0, Math.min(100, (currentIndex / selectedCount) * 100))
            : 0;
        progressBar.style.width = `${percent}%`;
    }
}

function resetFlagFrame() {
    if (flagImage) {
        flagImage.onload = null;
        flagImage.onerror = null;
        flagImage.classList.add('hidden');
        flagImage.removeAttribute('src');
    }

    flagFallback?.classList.remove('hidden');
}

function showFlag(question) {
    if (!flagImage || !flagFallback) {
        return;
    }

    flagImage.classList.add('hidden');
    flagFallback.classList.remove('hidden');
    flagImage.onload = null;
    flagImage.onerror = null;

    if (!question?.image) {
        flagImage.removeAttribute('src');
        return;
    }

    const revealImage = () => {
        flagImage.classList.remove('hidden');
        flagFallback.classList.add('hidden');
    };

    const revealFallback = () => {
        flagImage.classList.add('hidden');
        flagFallback.classList.remove('hidden');
    };

    flagImage.onload = revealImage;
    flagImage.onerror = revealFallback;
    flagImage.src = String(question.image);
    flagImage.alt = question.name || tr('prompt', 'Which country does this flag belong to?');

    if (flagImage.complete) {
        if (flagImage.naturalWidth > 0) {
            revealImage();
        } else {
            revealFallback();
        }
    }
}

function renderQuestionOptions(question) {
    if (!optionsWrap || !question) {
        return;
    }

    optionsWrap.innerHTML = '';
    const options = shuffle([
        question,
        ...shuffle(DATASET.filter((item) => item.code !== question.code)).slice(0, 3),
    ]);

    options.forEach((option) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'flag-option';
        button.dataset.optionCode = option.code;
        button.textContent = option.name;
        button.addEventListener('click', () => handleAnswer(button, option.code === question.code));
        optionsWrap.appendChild(button);
    });
}

function markCorrectAnswer(question) {
    const buttons = Array.from(optionsWrap?.querySelectorAll('.flag-option') || []);

    buttons.forEach((button) => {
        button.disabled = true;

        if (button.dataset.optionCode === question.code) {
            button.classList.add('is-correct');
        }
    });
}

function advanceToNextQuestion() {
    clearTransitionTimer();
    currentIndex += 1;

    if (currentIndex >= gameQuestions.length || currentIndex >= selectedCount) {
        finishGame();
        return;
    }

    renderQuestion();
}

function scheduleAdvance() {
    clearTransitionTimer();
    transitionTimerId = window.setTimeout(() => {
        transitionTimerId = 0;
        advanceToNextQuestion();
    }, ANSWER_REVEAL_DELAY_MS);
}

function handleTimeout() {
    if (!gameActive || answerLocked) {
        return;
    }

    answerLocked = true;
    stopQuestionTimer();
    currentStreak = 0;
    const question = gameQuestions[currentIndex];

    markCorrectAnswer(question);
    updateLiveStats();
    playSound(sounds.wrong);
    scheduleAdvance();
}

function startQuestionTimer() {
    stopQuestionTimer();
    questionTimeLeft = QUESTION_TIME_SECONDS;
    updateTimerVisuals();

    questionTimerId = window.setInterval(() => {
        questionTimeLeft = Math.max(0, questionTimeLeft - QUESTION_TIME_STEP);
        updateTimerVisuals();

        if (questionTimeLeft <= 0) {
            stopQuestionTimer();
            handleTimeout();
        }
    }, QUESTION_TIME_STEP_MS);
}

function renderQuestion() {
    const question = gameQuestions[currentIndex];

    if (!question) {
        finishGame();
        return;
    }

    answerLocked = false;
    updateLiveStats();
    updateTimerVisuals();
    showFlag(question);
    renderQuestionOptions(question);
    startQuestionTimer();
}

function handleAnswer(button, isCorrect) {
    if (!gameActive || answerLocked) {
        return;
    }

    answerLocked = true;
    stopQuestionTimer();

    const question = gameQuestions[currentIndex];
    markCorrectAnswer(question);

    if (isCorrect) {
        correctCount += 1;
        roundProgress.report(flagsRoundToken, correctCount);
        currentStreak += 1;
        bestStreak = Math.max(bestStreak, currentStreak);
        button.classList.add('is-correct');
        playSound(sounds.correct);
    } else {
        currentStreak = 0;
        button.classList.add('is-wrong');
        playSound(sounds.wrong);
    }

    updateLiveStats();
    scheduleAdvance();
}

function setGameVisibility(active) {
    introScreen?.classList.toggle('hidden', active);
    gameScreen?.classList.toggle('hidden', !active);
    if (appRoot) {
        appRoot.dataset.screen = active ? 'play' : 'settings';
    }
}

function setCountButtonBusy(busy) {
    countButtons.forEach((button) => {
        if (busy && Number(button.dataset.questionCount) === selectedCount) {
            button.setAttribute('aria-busy', 'true');
        } else {
            button.removeAttribute('aria-busy');
        }
    });
}

function setCountButtonsDisabled(disabled) {
    countButtons.forEach((button) => {
        button.disabled = disabled;
    });
}

function resetRoundState() {
    stopQuestionTimer();
    clearTransitionTimer();
    stopAllSounds();
    answerLocked = false;
    gameActive = false;
    startInFlight = false;
    startedAt = 0;
    gameQuestions = [];
    currentIndex = 0;
    correctCount = 0;
    currentStreak = 0;
    bestStreak = 0;
    questionTimeLeft = QUESTION_TIME_SECONDS;
    optionsWrap && (optionsWrap.innerHTML = '');
    resetFlagFrame();
    updateLiveStats();
    updateTimerVisuals();
}

function showIntroState({ closeModal = true } = {}) {
    resetRoundState();
    setGameVisibility(false);
    setCountButtonsDisabled(DATASET.length === 0);
    setIntroNotice(DATASET.length === 0 ? tr('emptyDataset', 'The flag dataset is not available yet.') : '');
    updateBestDisplay();

    if (closeModal) {
        pageUi?.closeModal({ restoreFocus: false });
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
    showIntroState();

    const message = tr('devtoolsPaused', 'Developer tools detected. Game paused.');
    setIntroNotice(message);

    try {
        alert(message);
    } catch (error) {}

    setTimeout(() => {
        devtoolsDetected = false;
    }, 1500);
}

function setResultPresentation(accuracy) {
    if (!resultIcon || !modalCard) {
        return;
    }

    let icon = 'result-neutral';
    let variant = 'neutral';

    if (accuracy >= 90) {
        icon = 'result-trophy';
        variant = 'victory';
    } else if (accuracy >= 70) {
        icon = 'result-medal';
        variant = 'victory';
    } else if (accuracy >= 50) {
        icon = 'result-map';
        variant = 'timeout';
    } else {
        icon = 'result-retry';
        variant = 'wrong';
    }

    modalCard.dataset.result = variant;
    resultIcon.className = `modal-icon ${variant === 'neutral' ? '' : variant}`.trim();
    resultIcon.replaceChildren();
    const resultIconNode = iconNode(icon);
    if (resultIconNode) {
        resultIcon.appendChild(resultIconNode);
    }
}

function finishGame() {
    stopQuestionTimer();
    clearTransitionTimer();
    stopSound(sounds.intro);
    gameActive = false;
    showResultFor(flagsRoundToken);
    flushGuestGate();

    if (progressBar) {
        progressBar.style.width = '100%';
    }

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
    resultTitle.textContent = tr('resultTitle', 'Round complete');
    resultPercent.textContent = formatText(tr('resultScore', ':correct / :total correct'), {
        correct: result.score,
        total: result.level,
    });

    if (result.score === result.level) {
        resultMotivation.textContent = tr('resultPerfect', 'Perfect accuracy. You really know these flags.');
    } else if (accuracy >= 80) {
        resultMotivation.textContent = tr('resultGreat', 'Strong result. A few more rounds and this will feel effortless.');
    } else if (accuracy >= 50) {
        resultMotivation.textContent = tr('resultGood', 'Good pace. Keep repeating the countries that slowed you down.');
    } else {
        resultMotivation.textContent = tr('resultRetry', 'Play again and push your score higher.');
    }

    finalScore.textContent = String(result.score);
    finalTotal.textContent = String(result.level);
    finalTime.textContent = formatText(tr('secondsFormat', ':count s'), { count: result.time });
    finalBest.textContent = bestLabel(bestEntry());
    finalStreak.textContent = String(result.streak);
    newRecordText.textContent = '';

    setResultPresentation(accuracy);
    pageUi?.openModal();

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

    setIntroNotice('');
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
        setIntroNotice(tr('emptyDataset', 'The flag dataset is not available yet.'));
        return;
    }

    startInFlight = true;
    setCountButtonsDisabled(true);
    setCountButtonBusy(true);

    showResultFor('');

    try {
        await startServerRound();
    } catch (error) {
        startInFlight = false;
        setCountButtonsDisabled(false);
        setCountButtonBusy(false);

        if (error?.nameRefused) {

            serverRefusedNames.set(playerName, error.nameRefused);
            showNameForbidden(playerName);
            pendingAutoStart = true;
            openNameModal();
            return;
        }

        if (!error?.guestGate) {
            setIntroNotice(error instanceof Error ? error.message : tr('startFailed', 'Secure game start failed. Please reload and try again.'));
        }

        return;
    }

    clearNameHint();
    playSound(sounds.intro);

    gameQuestions = shuffle(DATASET).slice(0, selectedCount);
    currentIndex = 0;
    correctCount = 0;
    currentStreak = 0;
    bestStreak = 0;
    startedAt = Date.now();
    questionTimeLeft = QUESTION_TIME_SECONDS;
    gameActive = true;
    answerLocked = false;
    startInFlight = false;
    setCountButtonBusy(false);

    setGameVisibility(true);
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
    notice.parentElement?.scrollIntoView?.({ block: 'nearest' });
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
            newRecordText.textContent = tr('newRecord', 'You set a new record!');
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

function closeResultModal() {
    pageUi?.closeModal({ restoreFocus: false });
    showIntroState({ closeModal: false });
    editNameBtn?.focus();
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
    countButtons.forEach((button) => {
        button.addEventListener('click', () => {
            setSelectedCount(Number(button.dataset.questionCount));
            startGame();
        });
    });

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
    resultRestartBtn?.addEventListener('click', closeResultModal);
}

function init() {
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
    const leaderboardModal = document.getElementById('leaderboard-modal');
    const leaderboardModalUi = initFreeGamePage({
        rootSelector: null,
        modalSelector: '#leaderboard-modal',
        lockBody: true,
        onCloseRequest: () => leaderboardModalUi.closeModal(),
    });
    document.getElementById('flags-leaderboard-btn')?.addEventListener('click', () => {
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
        controls: document.getElementById('flags-view-controls'),
        toggle: document.getElementById('flags-view-settings'),
        panel: document.getElementById('flags-view-panel'),
        fullscreenButton: document.getElementById('flags-fullscreen'),
        fullscreenTarget: appRoot,
        labels: {
            enter: tr('fullscreenEnter', 'Full screen'),
            exit: tr('fullscreenExit', 'Exit full screen'),
        },
    });

    restoreSoundPreference();
    updateSoundButton();
    initIdentity();
    bindEvents();
    updateNameState(getPlayerName());
    setSelectedCount(selectedCount);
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

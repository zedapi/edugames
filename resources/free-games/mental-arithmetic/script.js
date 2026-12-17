import { initFreeGamePage } from '../shared/page-ui';
import { normalizePlayerName, readSharedPlayerName as readStoredPlayerName, persistSharedPlayerName as persistPlayerName } from '../shared/player-name';
import { createRoundProgressReporter } from '../shared/round-progress';
import { createPlayTokenStore, isRefusedPlayToken, usernameRefusal } from '../shared/play-token';
import { sendFreeGameRequest } from '../shared/round-request';
import { initViewControls } from '../shared/view-controls';
import { generateSession, LIMITS } from './generator.js';
import { createAbacus, createInteractiveAbacus, fitValue } from './abacus.js';
import { STAGES, isStageNumber, matchesLegacyDefaults, matchesStage, nextStage, readPassedStages, resumeStage, stageSettings } from './stages.js';
import { armGuestGate, flushGuestGate, gateRefusalError, gateRefusedRound } from '../shared/guest-gate-rail.js';

const FREE_GAME_CONFIG = window.__FREE_GAME_CONFIG__ || {};
const LEADERBOARD_ENDPOINT = typeof LEADERBOARD_API !== 'undefined' && LEADERBOARD_API ? LEADERBOARD_API : String(FREE_GAME_CONFIG.leaderboardUrl || '');
const ROUND_ENDPOINT = String(FREE_GAME_CONFIG.roundUrl || '');
const ANALYTICS_ENDPOINT = String(FREE_GAME_CONFIG.analyticsUrl || '');
const INITIAL_LEADERBOARD = FREE_GAME_CONFIG.initialLeaderboard && typeof FREE_GAME_CONFIG.initialLeaderboard === 'object'
    ? FREE_GAME_CONFIG.initialLeaderboard
    : null;
const CURRENT_USER_NAME = typeof CURRENT_USER !== 'undefined' ? CURRENT_USER : '';
const CSRF_VALUE = typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '';
const roundProgress = createRoundProgressReporter({
    endpoint: String(FREE_GAME_CONFIG.progressUrl || ''),
    csrfToken: () => playTokens.csrf,
});
const ASSET_BASE = String(FREE_GAME_CONFIG.assetBase || '');
const BAD_WORDS_ENDPOINT = String(FREE_GAME_CONFIG.badWordsUrl || '/api/free-games/bad-words');
const LOCALE = String(FREE_GAME_CONFIG.locale || 'en');
const HIGH_SCORE_KEY = 'edugames:free-games:mental-arithmetic:high-score';
const SETTINGS_KEY = 'edugames:free-games:mental-arithmetic:settings';
const STAGES_KEY = 'edugames:free-games:mental-arithmetic:stages';
const ABACUS_KEY = 'edugames:free-games:mental-arithmetic:abacus';
const ABACUS_WIDE_QUERY = '(min-width: 768px)';
const ABACUS_RODS = Object.freeze({ narrow: 5, wide: 9 });
const ADVANCE_GUARD_MS = 250;
const CORRECT_HOLD_MS = 950;
const LOCALE_TAG = { uz: 'uz-UZ', ru: 'ru-RU', en: 'en-US', de: 'de-DE', es: 'es-ES' }[LOCALE] || 'en-US';

const TEXT = Object.freeze({
    namePlaceholder: 'Enter your name',
    nameHint: 'Enter your name for the leaderboard.',
    nameForbidden: 'This name contains blocked words. Please choose another one.',
    editName: 'Edit name',
    setName: 'Player name',
    leaderboardLoading: 'Loading...',
    leaderboardFailed: 'Could not load the leaderboard.',
    leaderboardAnonymous: 'Anonymous',
    leaderboardLevel: 'Difficulty :level/10',
    newRecord: 'You set a new record!',
    devtoolsPaused: 'Developer tools detected. Game paused.',
    go: 'Go',
    exampleProgress: 'Example :current of :total',
    shownProgress: 'Shown :current of :total',
    answerPrompt: 'What is the result?',
    stageName: 'Stage :n',
    modeAbacus: 'Abacus',
    rodLabel: 'Place value :place',
    digitChip: ':n-digit',
    sessionSummary: 'Examples: :examples · Numbers: :numbers · :digits · :pause',
    sessionSummaryPair: 'Examples: :examples · :digits · :pause',
    correctTitle: 'Correct',
    wrongTitle: 'Incorrect',
    abacusLabel: ':value on the abacus',
    minusSpoken: 'minus :n',
    stageClearedTitle: 'Stage :n passed',
    stageFailedTitle: 'Stage :n not passed yet',
    stageNext: 'Next: :name',
    stagePassRule: 'You need at least :n correct answers to pass.',
    stageNumbers: ':n numbers',
    summaryTitle: 'Session results',
    reviewYours: 'You: :answer',
    nextExample: 'Next example',
    finish: 'Finish',
    lawSimple: 'Simple',
    lawFive: 'Brothers',
    lawTen: 'Friends',
    lawMix: 'Mixed',
    comboUnavailable: 'This combination is too long or unsupported — pick another value.',
    zoomIn: 'Zoom in',
    zoomOut: 'Zoom out',
    zoomReset: 'Reset zoom',
    scoreNotSaved: 'This result was not saved to the leaderboard. Check your connection and play again.',
    fullscreenEnter: 'Full screen',
    fullscreenExit: 'Exit full screen',
    viewSettings: 'View settings',
    soundOn: 'Sound on',
    soundOff: 'Sound off',
    secondsShort: 's',
    roundBlocked: 'Secure game start failed. Please reload and try again.',
    ...(FREE_GAME_CONFIG.i18n || {}),
});

// ---------------------------------------------------------------------------
// Canonical scoring constants — mirror of FreeGameLeaderboardService PHP. A
// mismatch here means the server rejects the submission, so keep this in sync
// with mentalArithmeticDifficulty()/PointsPerHit()/Tier() (see 01-backend.md).
// ---------------------------------------------------------------------------
const SCORING = Object.freeze({
    lawMult: { simple: 1.0, five: 1.3, ten: 1.6, mix: 2.0 },
    opLawMult: 1.8, // multiply and divide
    digitMult: { 1: 1.0, 2: 1.6, 3: 2.2 },
});

function scoreDifficulty(settings) {
    const op = settings.operation;
    const lawMult = op === 'multiply' || op === 'divide'
        ? SCORING.opLawMult
        : (SCORING.lawMult[settings.law] ?? 1.0);
    const digitMult = SCORING.digitMult[settings.digits] ?? 1.0;
    const lengthMult = (op === 'add' || op === 'sub' || op === 'addsub')
        ? 1 + (settings.numbers - 2) * 0.05
        : 1.0;
    const pause = settings.pause_ms;
    const speedMult = pause <= 300 ? 1.6 : pause <= 600 ? 1.4 : pause <= 1000 ? 1.2 : pause <= 2000 ? 1.0 : 0.8;
    return lawMult * digitMult * lengthMult * speedMult;
}

function pointsPerHit(settings) {
    return Math.round(10 * scoreDifficulty(settings));
}

function tierFor(settings) {
    return Math.max(1, Math.min(10, Math.round(2 * scoreDifficulty(settings))));
}

// ---------------------------------------------------------------------------
// Helpers.
// ---------------------------------------------------------------------------
function tr(key, fallback = '') {
    return String(TEXT[key] ?? fallback);
}

function formatText(template, values = {}) {
    return Object.entries(values).reduce(
        (result, [k, v]) => result.replaceAll(`:${k}`, String(v)),
        String(template || ''),
    );
}

function clampInt(value, lo, hi, fallback) {
    const x = Math.round(Number(value));
    if (!Number.isFinite(x)) return fallback;
    return Math.min(hi, Math.max(lo, x));
}

function sleep(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

function safeJsonParse(raw) {
    if (!raw) return null;
    let text = String(raw).trim();
    if (text.charCodeAt(0) === 0xFEFF) text = text.slice(1);
    try {
        return JSON.parse(text);
    } catch (e) { /* fallthrough */ }
    const start = text.indexOf('{');
    const end = text.lastIndexOf('}');
    if (start >= 0 && end > start) {
        try {
            return JSON.parse(text.slice(start, end + 1));
        } catch (e) { /* ignore */ }
    }
    return null;
}

// Runtime-built nodes clone the server-rendered <template> icons, so the whole
// page uses one canonical icon set instead of a second font-based one.
function iconNode(name) {
    const template = document.querySelector(`[data-icon-template="${name}"]`);
    const source = template?.content?.firstElementChild;
    return source ? source.cloneNode(true) : null;
}

function setIcon(host, name) {
    if (!host) return;
    host.replaceChildren();
    const node = iconNode(name);
    if (node) host.appendChild(node);
}

function generateResultToken() {
    try {
        if (window.crypto && window.crypto.getRandomValues) {
            const bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            return Array.from(bytes).map((b) => b.toString(16).padStart(2, '0')).join('');
        }
    } catch (e) { /* ignore */ }
    const fallback = `${Date.now().toString(16)}${Math.random().toString(16).slice(2)}${Math.random().toString(16).slice(2)}`;
    return fallback.slice(0, 64);
}

// ---------------------------------------------------------------------------
// Sounds.
// ---------------------------------------------------------------------------
const soundPath = (file) => (ASSET_BASE ? `${ASSET_BASE}/sound/${file}` : `sound/${file}`);
const sounds = {
    intro: new Audio(soundPath('intro.mp3')),
    correct: new Audio(soundPath('puntos.mp3')),
    wrong: new Audio(soundPath('fallo.mp3')),
    gameOver: new Audio(soundPath('game_over.mp3')),
};

// Looping background music (starts after the intro jingle ends). `musicWanted`
// tracks whether the active session wants music playing, so the single
// persisted `soundEnabled` toolbar toggle can pause/resume it cleanly. The pool
// holds three mp3 tracks; one is picked per game start, never repeating the
// previous track (the last index rides in the persisted settings object).
const MUSIC_TRACKS = ['music-1.mp3', 'music-2.mp3', 'music-3.mp3'];
const music = new Audio();
music.loop = true;
let musicWanted = false;

// Volume factor (0..1) derived from the persisted 0–100 percent. Applied to the
// looping music and every sfx Audio so the toolbar volume stepper controls all
// game audio. Mute (soundEnabled=false) is independent of the level.
function volumeFactor() {
    return clampInt(settings.volumePercent, 0, 100, DEFAULT_SETTINGS.volumePercent) / 100;
}

function applyAudioVolume() {
    const v = volumeFactor();
    music.volume = v;
    for (const audio of Object.values(sounds)) {
        if (audio) audio.volume = v;
    }
}

// Uniform random pick per game, but never the same track twice in a row: when a
// previous index is known, pick uniformly from the other tracks. The chosen
// index is persisted so the "no repeat" rule survives reloads between games.
function pickMusicTrack() {
    const n = MUSIC_TRACKS.length;
    const last = Number.isInteger(settings.lastMusicIndex) ? settings.lastMusicIndex : -1;
    let idx;
    if (n > 1 && last >= 0 && last < n) {
        idx = Math.floor(Math.random() * (n - 1));
        if (idx >= last) idx += 1;
    } else {
        idx = Math.floor(Math.random() * n);
    }
    settings.lastMusicIndex = idx;
    saveSettings();
    music.src = soundPath(MUSIC_TRACKS[idx]);
    music.volume = volumeFactor();
}

function playSound(audio) {
    if (!audio || !settings.soundEnabled) return;
    try {
        audio.pause();
        audio.currentTime = 0;
        audio.volume = volumeFactor();
        const res = audio.play();
        if (res && typeof res.catch === 'function') res.catch(() => {});
    } catch (e) { /* ignore */ }
}

function startMusicPlayback() {
    if (!musicWanted || !settings.soundEnabled) return;
    try {
        const res = music.play();
        if (res && typeof res.catch === 'function') res.catch(() => {});
    } catch (e) { /* ignore */ }
}

function stopMusic() {
    musicWanted = false;
    for (const track of [music, sounds.intro]) {
        try {
            track.pause();
            track.currentTime = 0;
        } catch (e) { /* ignore */ }
    }
}

// Called synchronously inside the Boshlash click gesture: play the intro jingle
// immediately, then loop the background music when the intro ends (or if the
// intro's play() is rejected). Music also honors `soundEnabled` for later
// unmuting during the session.
function playIntroThenMusic() {
    musicWanted = true;
    pickMusicTrack();
    if (!settings.soundEnabled) return;
    const intro = sounds.intro;
    let handed = false;
    const toMusic = () => {
        if (handed) return;
        handed = true;
        startMusicPlayback();
    };
    try {
        intro.onended = toMusic;
        intro.pause();
        intro.currentTime = 0;
        const res = intro.play();
        if (res && typeof res.catch === 'function') res.catch(() => toMusic());
    } catch (e) {
        toMusic();
    }
}

// ---------------------------------------------------------------------------
// DOM references.
// ---------------------------------------------------------------------------
const $ = (id) => document.getElementById(id);

const appRoot = document.querySelector('.free-game-app');
const settingsPanel = $('ma-settings');
const shellEl = $('ma-shell');
const stage = $('ma-stage');
const boardEl = $('ma-board');
const startBtn = $('ma-start-btn');
const startHint = $('ma-start-hint');
const startSummary = $('ma-start-summary');
const footEl = $('ma-foot');
const customToggle = $('ma-custom-toggle');
const customPanel = $('ma-custom');
const abacusPanel = $('ma-abacus-panel');
const abacusBoard = $('ma-abacus-board');
const abacusTotal = $('ma-abacus-total');
const abacusClearBtn = $('ma-abacus-clear');
const backControl = $('ma-back');
const abortControl = $('ma-back-abort');

const countdownEl = $('ma-countdown');
const countdownNum = $('ma-countdown-num');
const flashEl = $('ma-flash');
const flashAbacus = $('ma-flash-abacus');
const termEl = $('ma-term');
const termSpoken = $('ma-term-spoken');
const dotsEl = $('ma-dots');
const progressEl = $('ma-progress');
const answerEl = $('ma-answer');
const answerPrompt = $('ma-answer-prompt');
const answerInput = $('ma-answer-input');
const keypad = $('ma-keypad');
const feedbackEl = $('ma-feedback');
const feedbackIcon = $('ma-feedback-icon');
const feedbackTitle = $('ma-feedback-title');
const feedbackTiles = $('ma-feedback-tiles');
const feedbackGiven = $('ma-feedback-given');
const feedbackAnswer = $('ma-feedback-answer');
const feedbackAbacus = $('ma-feedback-abacus');
const feedbackChain = $('ma-feedback-chain');
const feedbackNext = $('ma-feedback-next');
const askEl = $('ma-ask');
const askBtn = $('ma-ask-btn');
const revealEl = $('ma-reveal');
const revealAbacus = $('ma-reveal-abacus');
const revealValue = $('ma-reveal-value');
const revealChain = $('ma-reveal-chain');
const revealNext = $('ma-reveal-next');
const revealNextLabel = $('ma-reveal-next-label');

const scoreVal = $('score-val');
const highScoreDisplay = $('high-score-val');
const recordPill = $('ma-record');

const volDownBtn = $('ma-vol-down');
const volUpBtn = $('ma-vol-up');
const volLabel = $('ma-vol-label');
const zoomOutBtn = $('ma-zoom-out');
const zoomInBtn = $('ma-zoom-in');
const zoomLabel = $('ma-zoom-label');
const fullscreenBtn = $('ma-fullscreen');
const viewControls = $('ma-view-controls');
const viewSettingsBtn = $('ma-view-settings');
const zoomGroup = $('ma-zoom-group');
const soundToggleBtn = $('ma-sound-toggle');
const fullscreenTarget = appRoot;

const modal = $('modal');
const nameModal = $('name-modal');
const leaderboardModal = $('leaderboard-modal');
const trophyBtn = $('ma-leaderboard-btn');
const summaryLeaderboardBtn = $('ma-summary-leaderboard-btn');
const playerDisplayName = $('player-display-name');
const editNameBtn = $('edit-name-btn');
const nameModalTitle = $('name-modal-title');
const nameInput = $('player-name');
const playerNameHint = $('player-name-hint');
const nameSaveBtn = $('name-modal-save-btn');
const nameModalCloseButtons = Array.from(document.querySelectorAll('[data-name-modal-close]'));

// Preset chip values. The backend accepts any in-range int; the chips expose a
// curated subset, so persisted slider-era values snap to the nearest preset on
// load (LIMITS validation is unchanged — no backend/contract change).
const PRESETS = Object.freeze({
    numbers: [2, 3, 4, 5, 7, 10, 15, 20],
    examples: [5, 10, 15, 20, 30, 40],
    pause_ms: [500, 1000, 1500, 2000, 3000, 4000],
});

function snapToPreset(value, presets) {
    let best = presets[0];
    let bestDiff = Math.abs(presets[0] - Number(value));
    for (const preset of presets) {
        const diff = Math.abs(preset - Number(value));
        if (diff < bestDiff) {
            best = preset;
            bestDiff = diff;
        }
    }
    return best;
}

// ---------------------------------------------------------------------------
// Settings state.
// ---------------------------------------------------------------------------
const DEFAULT_SETTINGS = Object.freeze({
    method: 'individual',
    operation: 'addsub',
    law: 'simple',
    fiveFormulas: 'any',
    tenFormulas: 'any',
    numbers: 5,
    digits: 1,
    examples: 10,
    pause_ms: 1000,
    soundEnabled: true,
    volumePercent: 35,
    zoomPercent: 100,
    lastMusicIndex: -1,
    stage: 1,
});

// Operations that use the chain/law engine (multi-term add/subtract). Multiply
// and divide are the reduced 2-operand modes.
const CHAIN_OPS = ['add', 'sub', 'addsub'];
const isChainOp = (op) => CHAIN_OPS.includes(op);

let settings = { ...DEFAULT_SETTINGS };
let passedStages = [];
let abacus = null;
let abacusActive = false;
let session = null;
let runId = 0;
let pendingAnswerResolve = null;
let exampleStartAt = 0;
let submitLocked = false;
let submitInFlight = false;
const serverRefusedNames = new Map();
let mentalRoundToken = '';
let serverRoundLevel = 0;
const playTokens = createPlayTokenStore({
    endpoint: String(FREE_GAME_CONFIG.playTokenUrl || ''),
    csrfToken: CSRF_VALUE,
    initial: typeof MENTAL_PLAY_TOKEN !== 'undefined' ? MENTAL_PLAY_TOKEN : '',
});
let serverBest = null;
let devtoolsDetected = false;
let pageUi = null;
let nameModalUi = null;
let leaderboardModalUi = null;
let playerNameValue = '';
let pendingAutoStart = false;
let badWordsList = null;
let badWordsLoading = null;
let analyticsPinged = false;

function normalizeFormulaSet(value, all) {
    if (value === 'any') return 'any';
    if (Array.isArray(value)) {
        const set = value.map((x) => Math.round(Number(x))).filter((x) => all.includes(x));
        const unique = Array.from(new Set(set));
        return unique.length ? unique : 'any';
    }
    return 'any';
}

function readStoredSettings() {
    try {
        const raw = localStorage.getItem(SETTINGS_KEY);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object') return parsed;
        }
    } catch (e) { /* ignore */ }

    return {};
}

function loadSettings() {
    const stored = readStoredSettings();

    const next = { ...DEFAULT_SETTINGS };
    next.method = stored.method === 'group' ? 'group' : 'individual';
    next.operation = ['add', 'sub', 'addsub', 'multiply', 'divide'].includes(stored.operation) ? stored.operation : 'addsub';
    next.law = ['simple', 'five', 'ten', 'mix'].includes(stored.law) ? stored.law : 'simple';
    next.fiveFormulas = normalizeFormulaSet(stored.fiveFormulas, [1, 2, 3, 4]);
    next.tenFormulas = normalizeFormulaSet(stored.tenFormulas, [1, 2, 3, 4, 5, 6, 7, 8, 9]);
    next.numbers = clampInt(stored.numbers, LIMITS.numbers[0], LIMITS.numbers[1], DEFAULT_SETTINGS.numbers);
    next.digits = clampInt(stored.digits, LIMITS.digits[0], LIMITS.digits[1], DEFAULT_SETTINGS.digits);
    next.examples = clampInt(stored.examples, LIMITS.examples[0], LIMITS.examples[1], DEFAULT_SETTINGS.examples);
    next.pause_ms = clampInt(stored.pause_ms, LIMITS.pauseMs[0], LIMITS.pauseMs[1], DEFAULT_SETTINGS.pause_ms);
    // Snap slider-era stored values to the nearest chip preset.
    next.numbers = snapToPreset(next.numbers, PRESETS.numbers);
    next.examples = snapToPreset(next.examples, PRESETS.examples);
    next.pause_ms = snapToPreset(next.pause_ms, PRESETS.pause_ms);
    next.soundEnabled = stored.soundEnabled !== false;
    next.volumePercent = Math.round(clampInt(stored.volumePercent, 0, 100, DEFAULT_SETTINGS.volumePercent) / 10) * 10;
    next.zoomPercent = clampInt(stored.zoomPercent, 60, 150, DEFAULT_SETTINGS.zoomPercent);
    // Optional "no repeat" memory for music; -1 (or out of range) means "no
    // previous track", so the first pick is uniform.
    next.lastMusicIndex = Number.isInteger(stored.lastMusicIndex)
        && stored.lastMusicIndex >= 0 && stored.lastMusicIndex < MUSIC_TRACKS.length
        ? stored.lastMusicIndex
        : -1;
    // digit "3" is chain-op only; multiply/divide cap at 2.
    if (!isChainOp(next.operation) && next.digits > 2) next.digits = 2;

    let stage = null;
    if (Object.keys(stored).length === 0) stage = 1;
    else if (!('stage' in stored)) stage = matchesLegacyDefaults(next) ? 1 : null;
    else if (isStageNumber(stored.stage)) stage = stored.stage;
    if (stage !== null) {
        stage = resumeStage(stage, passedStages);
        Object.assign(next, stageSettings(stage));
    }
    next.stage = stage;

    return next;
}

function loadPassedStages() {
    try {
        return readPassedStages(localStorage.getItem(STAGES_KEY));
    } catch (e) {
        return [];
    }
}

function markStagePassed(n) {
    if (!isStageNumber(n) || passedStages.includes(n)) return;
    passedStages = [...passedStages, n].sort((a, b) => a - b);
    try {
        localStorage.setItem(STAGES_KEY, JSON.stringify(passedStages));
    } catch (e) {}
    updateStageBadges();
}

function loadAbacusActive() {
    try {
        return localStorage.getItem(ABACUS_KEY) === '1';
    } catch (e) {
        return false;
    }
}

function saveAbacusActive(on) {
    try {
        if (on) localStorage.setItem(ABACUS_KEY, '1');
        else localStorage.removeItem(ABACUS_KEY);
    } catch (e) { /* ignore */ }
}

function saveSettings() {
    try {
        localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings));
    } catch (e) { /* ignore */ }
}

/**
 * Build the backend-shaped settings object for scoring/submission. For
 * multiply/divide the validator forces law=simple, numbers=2, digits 1..2.
 */
function submissionSettings() {
    if (isChainOp(settings.operation)) {
        return {
            operation: settings.operation,
            law: settings.law,
            digits: settings.digits,
            numbers: settings.numbers,
            examples: settings.examples,
            pause_ms: settings.pause_ms,
        };
    }
    return {
        operation: settings.operation,
        law: 'simple',
        digits: Math.min(2, settings.digits),
        numbers: 2,
        examples: settings.examples,
        pause_ms: settings.pause_ms,
    };
}

// ---------------------------------------------------------------------------
// Settings UI wiring.
// ---------------------------------------------------------------------------
function setStartHint(message) {
    if (!startHint) return;
    startHint.textContent = String(message || '');
    startHint.hidden = !message;
    if (footEl) footEl.dataset.alert = message ? 'true' : 'false';
}

function clearStartHint() {
    if (!startHint) return;
    startHint.textContent = '';
    startHint.hidden = true;
    if (footEl) footEl.dataset.alert = 'false';
}

// Trial generation guard: generateSession() throws for infeasible combos (e.g.
// add + simple with a long chain, or sub + ten at digits=1). A few chain lengths
// sit at the edge of what a law admits, so the probe builds several examples
// rather than one — a single lucky draw used to pass here and then throw
// mid-session. The verdict is memoised because an infeasible combo burns the
// generator's whole retry budget on the UI thread, and every chip click re-probes.
const comboFeasibility = new Map();

function comboSignature() {
    const five = settings.fiveFormulas === 'any' ? 'any' : settings.fiveFormulas.join(',');
    const ten = settings.tenFormulas === 'any' ? 'any' : settings.tenFormulas.join(',');

    return [settings.operation, settings.law, five, ten, settings.numbers, settings.digits].join('|');
}

function probeCombo() {
    const signature = comboSignature();
    if (comboFeasibility.has(signature)) return comboFeasibility.get(signature);

    let feasible = true;
    try {
        generateSession({
            operation: settings.operation,
            law: settings.law,
            fiveFormulas: settings.fiveFormulas,
            tenFormulas: settings.tenFormulas,
            numbers: settings.numbers,
            digits: settings.digits,
            examples: 4,
            pause_ms: settings.pause_ms,
        });
    } catch (e) {
        feasible = false;
    }

    comboFeasibility.set(signature, feasible);
    return feasible;
}

function refreshComboFeasibility() {
    const feasible = probeCombo();
    if (startBtn) startBtn.disabled = !feasible;
    if (feasible) clearStartHint();
    else setStartHint(tr('comboUnavailable', 'This combination is too long or unsupported — pick another value.'));
    return feasible;
}

function setOpsActive() {
    const op = settings.operation;
    const activeMap = {
        add: op === 'add' || op === 'addsub',
        sub: op === 'sub' || op === 'addsub',
        multiply: op === 'multiply',
        divide: op === 'divide',
    };
    document.querySelectorAll('#ma-ops .ma-chip').forEach((btn) => {
        const active = !!activeMap[btn.dataset.op];
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
}

function setChipGroupActive(container, value) {
    if (!container) return;
    container.querySelectorAll('.ma-chip[data-value]').forEach((btn) => {
        const active = Number(btn.dataset.value) === Number(value);
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
}

function readFormulaChips(container) {
    const anyBtn = container.querySelector('[data-any]');
    if (anyBtn && anyBtn.classList.contains('is-active')) return 'any';
    const nums = Array.from(container.querySelectorAll('[data-formula].is-active'))
        .map((b) => parseInt(b.dataset.formula, 10))
        .filter((n) => Number.isFinite(n));
    return nums.length ? nums : 'any';
}

function setFormulaChip(btn, active) {
    btn.classList.toggle('is-active', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
}

function applyFormulaChips(container, value) {
    const anyBtn = container.querySelector('[data-any]');
    const isAny = value === 'any' || !Array.isArray(value) || value.length === 0;
    if (anyBtn) setFormulaChip(anyBtn, isAny);
    container.querySelectorAll('[data-formula]').forEach((b) => {
        const n = parseInt(b.dataset.formula, 10);
        setFormulaChip(b, !isAny && Array.isArray(value) && value.includes(n));
    });
}

function updateConditionalVisibility() {
    const chain = isChainOp(settings.operation);
    document.querySelectorAll('.ma-addsub-only').forEach((el) => {
        el.hidden = !chain;
    });

    if (chain) {
        const lawSection = $('ma-law-section');
        const fiveField = $('ma-five-field');
        const tenField = $('ma-ten-field');
        const numbersSection = $('ma-numbers-section');
        if (lawSection) lawSection.hidden = false;
        if (numbersSection) numbersSection.hidden = false;
        if (fiveField) fiveField.hidden = !(settings.law === 'five' || settings.law === 'mix');
        if (tenField) tenField.hidden = !(settings.law === 'ten' || settings.law === 'mix');
    }

    // digit "3" is chain-op only; drop to 2 if an invalid state is left over.
    if (!chain && settings.digits > 2) {
        settings.digits = 2;
    }
    setChipGroupActive($('ma-digits-chips'), settings.digits);
}

// Segmented Rejim control: one shared hint line shows the copy for the selected
// mode (the hint strings ride on data-attributes of the control container).
function updateMethodHint() {
    const group = document.querySelector('.ma-method');
    const hintEl = $('ma-method-hint');
    if (!group || !hintEl) return;
    let hint = group.dataset.hintIndividual || '';
    if (abacusActive) hint = group.dataset.hintAbacus || '';
    else if (settings.method === 'group') hint = group.dataset.hintGroup || '';
    hintEl.textContent = hint;
}

function applySettingsToUi() {
    document.querySelectorAll('input[name="ma-method"]').forEach((el) => {
        el.checked = el.value === (abacusActive ? 'abacus' : settings.method);
    });
    updateMethodHint();
    setOpsActive();
    document.querySelectorAll('input[name="ma-law"]').forEach((el) => {
        el.checked = el.value === settings.law;
    });
    applyFormulaChips($('ma-five-chips'), settings.fiveFormulas);
    applyFormulaChips($('ma-ten-chips'), settings.tenFormulas);

    setChipGroupActive($('ma-digits-chips'), settings.digits);
    setChipGroupActive($('ma-numbers-chips'), settings.numbers);
    setChipGroupActive($('ma-examples-chips'), settings.examples);
    setChipGroupActive($('ma-pause-chips'), settings.pause_ms);

    updateConditionalVisibility();
    refreshComboFeasibility();
    applyStageToUi();
    updateStartSummary();
    updateVolumeControls();
    fitStage();
    syncSoundButton();
}

function stageRadios() {
    return Array.from(document.querySelectorAll('input[name="ma-stage"]'));
}

function updateStageBadges() {
    stageRadios().forEach((el) => {
        const done = el.closest('.ma-stage-opt')?.querySelector('.ma-stage-opt__done');
        if (done) done.hidden = !passedStages.includes(Number(el.value));
    });
}

function applyStageToUi() {
    stageRadios().forEach((el) => {
        el.checked = Number(el.value) === settings.stage;
    });
    updateStageBadges();
}

function selectStage(n) {
    if (!isStageNumber(n)) return;
    settings.stage = n;
    Object.assign(settings, stageSettings(n));
    applySettingsToUi();
    saveSettings();
}

function reconcileStage() {
    if (settings.stage === null || matchesStage(settings, settings.stage)) return false;
    settings.stage = null;
    applyStageToUi();
    updateStartSummary();

    return true;
}

function commitCustomChange() {
    readSettingsFromUi();
    if (reconcileStage()) saveSettings();
}

function abacusRods() {
    return window.matchMedia?.(ABACUS_WIDE_QUERY).matches ? ABACUS_RODS.wide : ABACUS_RODS.narrow;
}

function renderAbacusTotal(value) {
    if (abacusTotal) abacusTotal.textContent = String(value);
    if (abacusClearBtn) abacusClearBtn.setAttribute('aria-disabled', value === 0 ? 'true' : 'false');
}

function mountAbacus() {
    if (!abacusBoard) return;
    const rods = abacusRods();
    if (abacus && abacus.rods === rods) return;
    const carried = abacus ? fitValue(abacus.getValue(), rods) : 0;
    const next = createInteractiveAbacus({
        rods,
        onChange: renderAbacusTotal,
        labels: {
            group: tr('modeAbacus', 'Abacus'),
            rod: (place) => formatText(tr('rodLabel', 'Place value :place'), { place }),
        },
    });
    next.setValue(carried);
    abacusBoard.replaceChildren(next.element);
    abacusPanel?.style.setProperty('--ma-abacus-ratio', next.ratio.toFixed(4));
    abacus = next;
    renderAbacusTotal(carried);
}

function setAbacusMode(on) {
    abacusActive = on;
    if (settingsPanel) settingsPanel.dataset.mode = on ? 'abacus' : 'drill';
    if (abacusPanel) abacusPanel.hidden = !on;
    if (on) mountAbacus();
    updateMethodHint();
}

function setCustomOpen(open) {
    if (customToggle) customToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (customPanel) customPanel.hidden = !open;
}

function formatPause(ms) {
    return `${ms / 1000}\u00a0${tr('secondsShort', 's')}`;
}

function updateStartSummary() {
    if (!startSummary) return;
    const sub = submissionSettings();
    const chain = isChainOp(sub.operation);
    const text = formatText(
        chain ? tr('sessionSummary', '') : tr('sessionSummaryPair', ''),
        {
            examples: sub.examples,
            numbers: sub.numbers,
            digits: formatText(tr('digitChip', ':n'), { n: sub.digits }),
            pause: formatPause(sub.pause_ms),
        },
    );
    startSummary.textContent = settings.stage
        ? `${formatText(tr('stageName', ':n'), { n: settings.stage })} · ${text}`
        : text;
}

function readSettingsFromUi() {
    const method = document.querySelector('input[name="ma-method"]:checked');
    if (method && method.value !== 'abacus') settings.method = method.value === 'group' ? 'group' : 'individual';
    updateMethodHint();

    const law = document.querySelector('input[name="ma-law"]:checked');
    settings.law = law && ['simple', 'five', 'ten', 'mix'].includes(law.value) ? law.value : 'simple';

    settings.fiveFormulas = readFormulaChips($('ma-five-chips'));
    settings.tenFormulas = readFormulaChips($('ma-ten-chips'));

    // numbers / examples / pause_ms / digits / operation are chip-driven and set
    // directly by their click handlers, so they are not re-read here. Sound is
    // controlled solely by the toolbar toggle (no settings checkbox).
    if (!isChainOp(settings.operation) && settings.digits > 2) settings.digits = 2;

    syncSoundButton();
    refreshComboFeasibility();
    updateStartSummary();
    saveSettings();
}

function wireSettingsControls() {
    document.querySelectorAll('input[name="ma-method"]').forEach((el) => {
        el.addEventListener('change', () => {
            if (el.value === 'abacus') {
                setAbacusMode(true);
                saveAbacusActive(true);
                return;
            }
            setAbacusMode(false);
            saveAbacusActive(false);
            readSettingsFromUi();
        });
    });

    abacusClearBtn?.addEventListener('click', () => {
        if (abacusClearBtn.getAttribute('aria-disabled') === 'true') return;
        abacus?.clear();
    });

    const wideQuery = window.matchMedia?.(ABACUS_WIDE_QUERY);
    wideQuery?.addEventListener?.('change', () => {
        if (abacusActive) mountAbacus();
    });

    document.querySelectorAll('#ma-ops .ma-chip').forEach((btn) => {
        btn.addEventListener('click', () => onOpChipClick(btn.dataset.op));
    });

    document.querySelectorAll('input[name="ma-law"]').forEach((el) => {
        el.addEventListener('change', () => {
            settings.law = el.value;
            updateConditionalVisibility();
            commitCustomChange();
        });
    });

    wireFormulaChips($('ma-five-chips'));
    wireFormulaChips($('ma-ten-chips'));

    document.querySelectorAll('#ma-digits-chips .ma-chip').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (btn.hidden) return;
            settings.digits = Number(btn.dataset.value) || 1;
            setChipGroupActive($('ma-digits-chips'), settings.digits);
            commitCustomChange();
        });
    });

    stageRadios().forEach((el) => {
        el.addEventListener('change', () => selectStage(Number(el.value)));
    });

    customToggle?.addEventListener('click', () => setCustomOpen(customToggle.getAttribute('aria-expanded') !== 'true'));

    wirePresetChips('ma-numbers-chips', 'numbers');
    wirePresetChips('ma-examples-chips', 'examples');
    wirePresetChips('ma-pause-chips', 'pause_ms');
}

// Operation chips: Qo'shish (add) and Ayirish (sub) are a multi-selectable
// family (both on => 'addsub'); Ko'paytirish (multiply) and Bo'lish (divide) are
// exclusive single choices. At least one chip is always selected — clicking the
// last active add/sub chip is a no-op rather than clearing the selection.
function onOpChipClick(op) {
    const cur = settings.operation;
    if (op === 'multiply' || op === 'divide') {
        settings.operation = op;
    } else {
        const fromChain = isChainOp(cur);
        let addOn = fromChain && (cur === 'add' || cur === 'addsub');
        let subOn = fromChain && (cur === 'sub' || cur === 'addsub');
        if (!fromChain) {
            // coming from multiply/divide: start the family at just this chip.
            addOn = op === 'add';
            subOn = op === 'sub';
        } else if (op === 'add') {
            addOn = !addOn;
        } else {
            subOn = !subOn;
        }
        if (!addOn && !subOn) return; // keep the last selected chip active
        settings.operation = addOn && subOn ? 'addsub' : (addOn ? 'add' : 'sub');
    }
    setOpsActive();
    updateConditionalVisibility();
    commitCustomChange();
}

function wirePresetChips(containerId, key) {
    const container = $(containerId);
    if (!container) return;
    container.querySelectorAll('.ma-chip[data-value]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const value = Number(btn.dataset.value);
            if (!Number.isFinite(value)) return;
            settings[key] = value;
            setChipGroupActive(container, value);
            commitCustomChange();
        });
    });
}

function wireFormulaChips(container) {
    if (!container) return;
    container.querySelectorAll('button').forEach((btn) => {
        btn.addEventListener('click', () => {
            const anyBtn = container.querySelector('[data-any]');
            if (btn.dataset.any) {
                container.querySelectorAll('[data-formula]').forEach((b) => setFormulaChip(b, false));
                setFormulaChip(btn, true);
            } else {
                setFormulaChip(btn, !btn.classList.contains('is-active'));
                if (anyBtn) setFormulaChip(anyBtn, false);
                const anySelected = container.querySelector('[data-formula].is-active');
                if (!anySelected && anyBtn) setFormulaChip(anyBtn, true);
            }
            commitCustomChange();
        });
    });
}

// ---------------------------------------------------------------------------
// Screen switching.
// ---------------------------------------------------------------------------
// One screen is mounted at a time. data-screen drives the shell's scroll mode,
// the pinned counter and the identity control, so CSS never has to guess which
// surface the fitter is measuring.
function setScreen(name) {
    if (appRoot) {
        appRoot.dataset.screen = name;
        // The play screen describes the running session, the settings screen the chips.
        appRoot.dataset.method = name === 'play' && session ? session.method : settings.method;
    }
    hideProgress();
}

function showSettings() {
    if (settingsPanel) settingsPanel.hidden = false;
    if (stage) stage.hidden = true;
    hideAllStageScreens();
    setScreen('settings');
    updateBackControl(false);
    clearAutoFitZoom();
    fitStage();
}

function showStage() {
    if (settingsPanel) settingsPanel.hidden = true;
    if (stage) stage.hidden = false;
    setScreen('play');
    updateBackControl(true);
    armAutoFitZoom();
    if (stage) stage.style.transition = 'none';
    fitStage();
    if (stage) {
        void stage.offsetWidth;
        stage.style.transition = '';
    }
    shellEl?.focus({ preventScroll: true });
}

function isStageActive() {
    return !!(stage && !stage.hidden);
}

// Two controls occupy the same corner rather than one that changes meaning: the
// settings screen has a link to the hub, an active session has a button that
// aborts (stop timers/audio, exit fullscreen) without navigating.
function updateBackControl(inSession) {
    if (backControl) backControl.hidden = inSession;
    if (abortControl) abortControl.hidden = !inSession;
}

function hideAllStageScreens() {
    [countdownEl, flashEl, answerEl, feedbackEl, askEl, revealEl].forEach((el) => {
        if (el) el.hidden = true;
    });
}

function showScreen(name) {
    hideAllStageScreens();
    const map = { countdown: countdownEl, flash: flashEl, answer: answerEl, feedback: feedbackEl, ask: askEl, reveal: revealEl };
    const el = map[name];
    if (el) el.hidden = false;
    scheduleFit();
}

// ---------------------------------------------------------------------------
// Term / chain rendering.
// ---------------------------------------------------------------------------
function termParts(example) {
    if (example.op === 'multiply') return [{ text: `${example.a} × ${example.b}`, negative: false }];
    if (example.op === 'divide') return [{ text: `${example.a} ÷ ${example.b}`, negative: false }];
    return example.terms.map((t, i) => {
        if (t < 0) return { text: `−${Math.abs(t)}`, negative: true };
        return { text: i === 0 ? String(t) : `+${t}`, negative: false };
    });
}

function chainString(example) {
    if (example.op === 'multiply') return `${example.a} × ${example.b} = ${example.answer}`;
    if (example.op === 'divide') return `${example.a} ÷ ${example.b} = ${example.answer}`;
    const parts = example.terms.map((t, i) => {
        if (i === 0) return String(t);
        return t < 0 ? ` − ${Math.abs(t)}` : ` + ${t}`;
    });
    return `${parts.join('')} = ${example.answer}`;
}

function renderTerm(part) {
    termEl.textContent = part.text;
    termEl.classList.toggle('is-negative', part.negative);
    termEl.classList.toggle('is-expr', /[×÷]/.test(part.text));
    termEl.classList.remove('is-pop');
    void termEl.offsetWidth;
    termEl.classList.add('is-pop');
}

function spokenTerm(example, index, part) {
    if (example.op === 'multiply' || example.op === 'divide') return part.text;
    const size = Math.abs(example.terms[index]);

    return part.negative ? formatText(tr('minusSpoken', 'minus :n'), { n: size }) : String(size);
}

function showAbacusImage(host, value, { decorative = false, showDigits = true } = {}) {
    if (!host) return;
    const whole = Math.abs(Math.trunc(Number(value))) || 0;
    host.replaceChildren(createAbacus({
        value: whole,
        rods: String(whole).length,
        label: formatText(tr('abacusLabel', ':value on the abacus'), { value: whole }),
        decorative,
        showDigits,
    }));
}

function buildDots(count) {
    if (!dotsEl) return;
    dotsEl.innerHTML = '';
    for (let i = 0; i < count; i++) {
        const dot = document.createElement('span');
        dot.className = 'ma-dot';
        dotsEl.appendChild(dot);
    }
}

function setActiveDot(index) {
    if (!dotsEl) return;
    Array.from(dotsEl.children).forEach((dot, i) => {
        dot.classList.toggle('is-done', i < index);
        dot.classList.toggle('is-active', i === index);
    });
}

// An empty live region is not a counter, so the badge leaves the tree with
// nothing in it and only the writer below ever brings it back.
function hideProgress() {
    if (!progressEl) return;
    progressEl.hidden = true;
    progressEl.removeAttribute('title');
    const label = $('ma-progress-label');
    const value = $('ma-progress-value');
    if (label) label.textContent = '';
    if (value) value.textContent = '';
}

// The glyph is decorative; the sentence beside it is what a screen reader announces.
function updateProgress(index, total) {
    if (!progressEl) return;
    const spoken = formatText(tr('exampleProgress', 'Example :current of :total'), { current: index + 1, total });
    const label = $('ma-progress-label');
    const value = $('ma-progress-value');
    if (label) label.textContent = spoken;
    if (value) value.textContent = `${index + 1}/${total}`;
    progressEl.setAttribute('title', spoken);
    progressEl.hidden = false;
}

// ---------------------------------------------------------------------------
// Game flow (state machine).
// ---------------------------------------------------------------------------
async function runCountdown(my) {
    showScreen('countdown');
    const goText = tr('go', 'Go');
    const steps = ['3', '2', '1', goText];
    for (const step of steps) {
        if (my !== runId) return;
        countdownNum.textContent = step;
        countdownNum.classList.toggle('is-word', step === goText);
        countdownNum.classList.remove('is-pop');
        void countdownNum.offsetWidth;
        countdownNum.classList.add('is-pop');
        await sleep(700);
    }
}

async function flashExample(my, example, index, total) {
    showScreen('flash');
    updateProgress(index, total);
    const parts = termParts(example);
    const withAbacus = session?.stage === 1 && Array.isArray(example.terms);
    if (flashAbacus) flashAbacus.hidden = !withAbacus;
    buildDots(parts.length);
    const gap = Math.min(80, settings.pause_ms * 0.1);

    for (let i = 0; i < parts.length; i++) {
        if (my !== runId) return;
        setActiveDot(i);
        renderTerm(parts[i]);
        if (termSpoken) termSpoken.textContent = spokenTerm(example, i, parts[i]);
        if (withAbacus) showAbacusImage(flashAbacus, example.terms[i], { decorative: true, showDigits: false });
        await sleep(settings.pause_ms);
        if (my !== runId) return;
        termEl.textContent = '';
        if (termSpoken) termSpoken.textContent = '';
        if (flashAbacus) flashAbacus.replaceChildren();
        await sleep(gap);
    }
}

function askAnswer(my) {
    return new Promise((resolve) => {
        pendingAnswerResolve = resolve;
        showScreen('answer');
        answerPrompt.textContent = tr('answerPrompt', 'Enter the answer:');
        answerInput.value = '';
        exampleStartAt = performance.now();
        setTimeout(() => {
            if (my === runId) answerInput.focus();
        }, 30);
    });
}

function resolveAnswer(value) {
    if (!pendingAnswerResolve) return;
    const resolve = pendingAnswerResolve;
    pendingAnswerResolve = null;
    resolve(value);
}

function submitTypedAnswer() {
    if (!pendingAnswerResolve) return;
    const raw = String(answerInput.value || '').trim();
    if (raw === '') return;
    resolveAnswer(raw);
}

let pendingAdvance = null;
let heldRepeat = false;

function waitForAdvance(button) {
    return new Promise((resolve) => {
        heldRepeat = false;
        pendingAdvance = { resolve, button, readyAt: performance.now() + ADVANCE_GUARD_MS };
        button.focus({ preventScroll: true });
    });
}

function advance(button = null) {
    if (!pendingAdvance || heldRepeat) return;
    if (button && pendingAdvance.button !== button) return;
    if (performance.now() < pendingAdvance.readyAt) return;
    const { resolve } = pendingAdvance;
    pendingAdvance = null;
    resolve(true);
}

function releasePendingAdvance() {
    if (!pendingAdvance) return;
    const { resolve } = pendingAdvance;
    pendingAdvance = null;
    resolve(false);
}

function overlayOpen() {
    return [modal, nameModal, leaderboardModal].some((el) => el?.classList.contains('is-open'))
        || !!(zoomGroup && !zoomGroup.hidden);
}

function wireAdvanceControls() {
    [askBtn, feedbackNext, revealNext].forEach((button) => {
        if (!button) return;
        button.addEventListener('click', () => advance(button));
        button.addEventListener('keydown', (event) => {
            if (!event.repeat) return;
            heldRepeat = true;
            event.preventDefault();
        });
        button.addEventListener('keyup', () => {
            setTimeout(() => {
                heldRepeat = false;
            }, 0);
        });
    });

    document.addEventListener('keydown', (event) => {
        if (!pendingAdvance || session?.method !== 'group') return;
        if (event.key !== 'ArrowRight' && event.key !== 'PageDown') return;
        if (event.repeat || event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey) return;
        if (overlayOpen()) return;
        event.preventDefault();
        advance();
    });
}

async function showFeedback(my, example, userAnswer, correct) {
    showScreen('feedback');
    feedbackEl.dataset.state = correct ? 'correct' : 'wrong';
    setIcon(feedbackIcon, correct ? 'correct' : 'wrong');
    feedbackTitle.textContent = correct ? tr('correctTitle', 'Correct') : tr('wrongTitle', 'Incorrect');
    showAbacusImage(feedbackAbacus, example.answer);
    feedbackTiles.hidden = correct;
    feedbackChain.hidden = correct;
    feedbackNext.hidden = correct;
    if (correct) {
        playSound(sounds.correct);
        feedbackGiven.textContent = '';
        feedbackAnswer.textContent = '';
        feedbackChain.textContent = '';
        await sleep(CORRECT_HOLD_MS);
        return;
    }
    playSound(sounds.wrong);
    feedbackGiven.textContent = String(userAnswer);
    feedbackAnswer.textContent = String(example.answer);
    feedbackChain.textContent = chainString(example);
    await waitForAdvance(feedbackNext);
}

async function revealGroupAnswer(my, example, last) {
    revealValue.textContent = '';
    revealChain.textContent = '';
    showScreen('ask');
    await waitForAdvance(askBtn);
    if (my !== runId) return;
    showScreen('reveal');
    revealValue.textContent = String(example.answer);
    revealValue.classList.toggle('is-long', String(example.answer).length >= 4);
    showAbacusImage(revealAbacus, example.answer);
    revealChain.textContent = chainString(example);
    if (revealNextLabel) revealNextLabel.textContent = last ? tr('finish', 'Finish') : tr('nextExample', 'Next example');
    await waitForAdvance(revealNext);
}

async function runSession(my) {
    showStage();
    session.results = [];
    session.correctCount = 0;
    session.startAt = performance.now();

    await runCountdown(my);
    if (my !== runId) return;

    const total = session.examples.length;
    for (let i = 0; i < total; i++) {
        if (my !== runId) return;
        session.index = i;
        const example = session.examples[i];
        await flashExample(my, example, i, total);
        if (my !== runId) return;

        if (session.method === 'group') {
            await revealGroupAnswer(my, example, i === total - 1);
            if (my !== runId) return;
            session.results.push({ example, userAnswer: null, correct: null, timeMs: 0 });
        } else {
            const answer = await askAnswer(my);
            if (my !== runId || answer === null) return;
            const timeMs = Math.max(0, Math.round(performance.now() - exampleStartAt));
            const correct = Number(answer) === example.answer;
            if (correct) {
                session.correctCount += 1;
                roundProgress.report(mentalRoundToken, session.correctCount * pointsPerHit(submissionSettings()));
            }
            session.results.push({ example, userAnswer: answer, correct, timeMs });
            updateLiveStats();
            await showFeedback(my, example, answer, correct);
            if (my !== runId) return;
        }
    }

    if (my !== runId) return;
    finishSession(my);
}

function updateLiveStats() {
    if (!session) return;
    if (session.method === 'individual') {
        if (scoreVal) scoreVal.textContent = String(session.correctCount * pointsPerHit(submissionSettings()));
    }
}

// ---------------------------------------------------------------------------
// Summary.
// ---------------------------------------------------------------------------
const RESULT_BANDS = Object.freeze({ pass: 70, partial: 40 });

function getLocalHighScore() {
    const stored = localStorage.getItem(HIGH_SCORE_KEY);
    return stored ? parseInt(stored, 10) || 0 : 0;
}

function saveLocalHighScore(value) {
    if (value > getLocalHighScore()) {
        try {
            localStorage.setItem(HIGH_SCORE_KEY, String(value));
        } catch (e) { /* ignore */ }
    }
}

function getServerHighScore() {
    return Number(serverBest?.score || 0);
}

function bestKnownScore() {
    return Math.max(getLocalHighScore(), getServerHighScore());
}

function updateHighScoreDisplay() {
    const best = bestKnownScore();
    if (highScoreDisplay) highScoreDisplay.textContent = String(best);
    if (recordPill) recordPill.hidden = best <= 0;
    setText('ma-sum-record', best);
}

function launchConfetti() {
    const shell = shellEl || document.body;
    const colors = ['#f43f5e', '#f97316', '#eab308', '#22c55e', '#38bdf8', '#8b5cf6'];
    for (let i = 0; i < 36; i++) {
        const piece = document.createElement('span');
        piece.className = 'ma-confetti';
        piece.style.left = `${Math.random() * 100}%`;
        piece.style.background = colors[i % colors.length];
        piece.style.animationDelay = `${Math.random() * 0.35}s`;
        piece.style.setProperty('--x', `${(Math.random() * 2 - 1) * 120}px`);
        shell.appendChild(piece);
        setTimeout(() => piece.remove(), 1600);
    }
}

function renderReview(individual) {
    const wrap = $('ma-review');
    const list = $('ma-review-list');
    if (!wrap || !list) return;
    list.replaceChildren();
    session.results.forEach((res) => {
        const row = document.createElement('div');
        row.className = 'ma-review__row';
        if (individual) row.classList.add(res.correct ? 'is-correct' : 'is-wrong');

        const expr = document.createElement('span');
        expr.className = 'ma-review__expr';
        expr.textContent = chainString(res.example);
        row.appendChild(expr);

        if (individual) {
            if (!res.correct) {
                const ans = document.createElement('span');
                ans.className = 'ma-review__answer';
                ans.textContent = formatText(tr('reviewYours', 'You: :answer'), { answer: res.userAnswer == null || res.userAnswer === '' ? '—' : res.userAnswer });
                row.appendChild(ans);
            }
            const mark = document.createElement('span');
            mark.className = 'ma-review__mark';
            setIcon(mark, res.correct ? 'correct' : 'wrong');
            row.appendChild(mark);
        }
        list.appendChild(row);
    });
    wrap.hidden = false;
}

function stagePassMark(total) {
    return Math.ceil((total * RESULT_BANDS.pass) / 100);
}

function stageLabel(n) {
    const def = STAGES[n - 1];
    const technique = tr({ simple: 'lawSimple', five: 'lawFive', ten: 'lawTen', mix: 'lawMix' }[def.law], '');
    const variant = def.variant === 'digits'
        ? formatText(tr('digitChip', ':n-digit'), { n: def.digits })
        : formatText(tr('stageNumbers', ':n numbers'), { n: def.numbers });

    return `${technique}, ${variant}`;
}

function formatClock(seconds) {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

function finishSession(my) {
    if (my !== runId) return;
    const individual = session.method === 'individual';
    const total = session.examples.length;
    const correct = session.correctCount;
    const duration = Math.max(1, Math.round((performance.now() - session.startAt) / 1000));
    session.duration = duration;

    const sub = submissionSettings();
    const tier = tierFor(sub);
    const score = correct * pointsPerHit(sub);
    session.tier = tier;
    session.score = score;

    const stagePlay = individual && !!session.stage;
    const passed = stagePlay && correct >= stagePassMark(total);
    if (passed) markStagePassed(session.stage);
    const upcoming = passed ? nextStage(session.stage) : null;
    session.nextStage = upcoming;

    const percent = individual && total > 0 ? Math.round((correct / total) * 100) : 0;
    const band = percent >= RESULT_BANDS.pass ? 'victory' : (percent >= RESULT_BANDS.partial ? 'partial' : 'wrong');

    const modalCard = modal?.querySelector('.modal-card');
    if (modalCard) modalCard.dataset.result = individual ? band : 'neutral';

    document.querySelectorAll('.ma-answer-only').forEach((el) => {
        el.hidden = !individual;
    });
    const tierTile = $('ma-sum-tier-tile');
    if (tierTile) tierTile.hidden = !individual || stagePlay;

    setText('result-title', stagePlay
        ? formatText(tr(passed ? 'stageClearedTitle' : 'stageFailedTitle', ''), { n: session.stage })
        : tr('summaryTitle', ''));
    setText('result-percent', individual
        ? `${correct} / ${total}`
        : formatText(tr('shownProgress', 'Shown: :current/:total'), { current: total, total }));

    const note = $('ma-summary-note');
    if (note) {
        let noteText = '';
        if (stagePlay && !passed) noteText = formatText(tr('stagePassRule', ''), { n: stagePassMark(total) });
        else if (upcoming) noteText = formatText(tr('stageNext', ''), { name: stageLabel(upcoming) });
        note.textContent = noteText;
        note.hidden = noteText === '';
    }

    setText('ma-sum-duration', formatClock(duration));
    setText('ma-sum-tier', `${tier} / 10`);
    setText('ma-sum-score', score);

    const nextBtn = $('ma-next-stage-btn');
    if (nextBtn) nextBtn.hidden = !upcoming;
    const againBtn = $('ma-again-btn');
    if (againBtn) {
        againBtn.classList.toggle('restart-btn', !upcoming);
        againBtn.classList.toggle('home-btn', !!upcoming);
    }

    renderReview(individual);
    setNewRecordText(false);
    setSubmitError('');

    const previousBest = bestKnownScore();

    if (individual) {
        updateLiveStats();
        saveLocalHighScore(score);
    }
    updateHighScoreDisplay();

    stopMusic();
    playSound(sounds.gameOver);
    openSummaryModal();
    flushGuestGate();

    if (individual && percent >= 90) launchConfetti();

    if (individual && score > 0) {
        submitScore(duration, previousBest);
    }
}

function setText(id, value) {
    const el = $(id);
    if (el) el.textContent = String(value);
}

function setNewRecordText(visible) {
    const el = $('new-record-text');
    if (!el) return;
    el.textContent = visible ? tr('newRecord', 'You set a new record!') : '';
    el.style.display = visible ? 'block' : 'none';
}

function setSubmitError(message) {
    const el = $('ma-submit-error');
    if (!el) return;
    el.textContent = String(message || '');
    el.hidden = !message;
}

function openSummaryModal() {
    if (pageUi) pageUi.openModal();
    else if (modal) modal.classList.add('is-open');
}

function closeSummaryModal({ restoreFocus = true } = {}) {
    if (pageUi) pageUi.closeModal({ restoreFocus });
    else if (modal) modal.classList.remove('is-open');
}

// ---- Leaderboard modal (reuses the shared fetch/render into #leaderboard-*) ----
function openLeaderboardModal() {
    if (!leaderboardModal) return;
    if (leaderboardModalUi) leaderboardModalUi.openModal();
    else leaderboardModal.classList.add('is-open');
    // Refresh in the background so an open modal shows current standings.
    loadLeaderboard();
}

function closeLeaderboardModal({ restoreFocus = true } = {}) {
    if (!leaderboardModal) return;
    if (leaderboardModalUi) leaderboardModalUi.closeModal({ restoreFocus });
    else leaderboardModal.classList.remove('is-open');
}

// Summary footer "Reyting" button: hand off from the summary modal to the
// leaderboard modal (never both open at once).
function openLeaderboardFromSummary() {
    backToSettings();
    openLeaderboardModal();
}

// ---------------------------------------------------------------------------
// Start / abort.
// ---------------------------------------------------------------------------
function abortRun() {
    runId += 1;
    stopMusic();
    releasePendingAdvance();
    if (pendingAnswerResolve) {
        const resolve = pendingAnswerResolve;
        pendingAnswerResolve = null;
        resolve(null);
    }
}

async function startGame() {
    // The gate below and the round mint must read one method, so the DOM is taken first.
    readSettingsFromUi();
    // The nickname is a leaderboard fact, so only the scoring method asks for it;
    // submitScore() re-checks it independently and is the actual refusal.
    if (settings.method === 'individual') {
        const name = getPlayerName();
        if (!name) {
            showSettings();
            showNameRequired();
            pendingAutoStart = true;
            openNameModal();
            return;
        }
        if (!isNameAllowed(name)) {
            showSettings();
            showNameForbidden(name);
            pendingAutoStart = true;
            openNameModal();
            return;
        }
    }
    clearNameHint();
    requestCardFullscreen();

    abortRun();
    // Intro jingle must start inside this click gesture; music loops when it ends.
    playIntroThenMusic();
    const my = ++runId;

    startBtn.disabled = true;

    // The session is built before the server round is minted: a generator that cannot
    // satisfy the chosen chain length would otherwise leave a bound round behind.
    let built;
    try {
        built = generateSession({
            operation: settings.operation,
            law: settings.law,
            fiveFormulas: settings.fiveFormulas,
            tenFormulas: settings.tenFormulas,
            numbers: settings.numbers,
            digits: settings.digits,
            examples: settings.examples,
            pause_ms: settings.pause_ms,
        });
    } catch (e) {
        // The generator's message is an untranslated technical string; a player
        // who picked an edge-case chain length gets the same hint the probe shows.
        comboFeasibility.set(comboSignature(), false);
        showSettings();
        if (startBtn) startBtn.disabled = true;
        stopMusic();
        setStartHint(tr('comboUnavailable', 'This combination is too long or unsupported — pick another value.'));
        return;
    }

    if (settings.method === 'individual') {
        try {
            await startServerRound(submissionSettings());
        } catch (error) {
            startBtn.disabled = false;
            showSettings();
            stopMusic();
            if (error?.nameRefused) {
                serverRefusedNames.set(getPlayerName(), error.nameRefused);
                showNameForbidden(getPlayerName());
                pendingAutoStart = true;
                openNameModal();
                return;
            }

            if (!error?.guestGate) {
                showStartError();
            }

            return;
        }
        if (my !== runId) return;
    } else {
        pingAnalytics();
    }

    startBtn.disabled = false;

    session = {
        examples: built.examples,
        index: 0,
        results: [],
        correctCount: 0,
        method: settings.method,
        stage: settings.stage,
    };

    if (scoreVal) scoreVal.textContent = '0';

    runSession(my);
}

function showStartError() {
    stopMusic();
    setStartHint(tr('roundBlocked', 'Secure game start failed. Please reload and try again.'));
}

function backToSettings() {
    abortRun();
    closeSummaryModal({ restoreFocus: false });
    if (document.fullscreenElement) {
        try {
            document.exitFullscreen();
        } catch (e) { /* ignore */ }
    }
    showSettings();
    updateHighScoreDisplay();
    startBtn?.focus({ preventScroll: true });
}

function playAgain() {
    closeSummaryModal();
    startGame();
}

function playNextStage() {
    const upcoming = session?.nextStage;
    if (!isStageNumber(upcoming)) return;
    closeSummaryModal();
    selectStage(upcoming);
    startGame();
}

// ---------------------------------------------------------------------------
// Server round + analytics + submit.
// ---------------------------------------------------------------------------
// The settings travel with the round start, not with the submit: the server
// binds them there and recomputes the score from its own copy, so the tier it
// returns is the one the result will be judged against.
async function startServerRound(sub) {
    if (!ROUND_ENDPOINT) return true;

    const { response, data } = await sendFreeGameRequest({
        url: ROUND_ENDPOINT,
        playTokens,
        fields: () => ({
            level: tierFor(sub),
            settings: sub,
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

    mentalRoundToken = String(data.round_token || '');
    armGuestGate(data);
    serverRoundLevel = Number.isFinite(Number(data.level)) ? Number(data.level) : 0;
    roundProgress.reset();
    submitLocked = false;
    submitInFlight = false;
    return true;
}

async function postAnalytics(retried = false) {
    const res = await fetch(ANALYTICS_ENDPOINT, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': playTokens.csrf,
        },
        body: JSON.stringify({ play_token: playTokens.value }),
    });

    if (res.ok || retried) return;

    const data = await res.json().catch(() => null);

    if (isRefusedPlayToken(res.status, data) && await playTokens.refresh()) {
        await postAnalytics(true);
    }
}

function pingAnalytics() {
    if (analyticsPinged || !ANALYTICS_ENDPOINT) return;
    analyticsPinged = true;
    try {
        postAnalytics().catch(() => {});
    } catch (e) { /* ignore */ }
}

async function submitScore(durationSeconds, previousBestScore) {
    if (submitLocked || submitInFlight || !mentalRoundToken) return;

    const roundToken = mentalRoundToken;
    const name = getPlayerName();
    if (!name) {
        showNameRequired();
        return;
    }
    if (!isNameAllowed(name)) {
        showNameForbidden(name);
        return;
    }

    const sub = submissionSettings();
    const level = serverRoundLevel || tierFor(sub);
    const score = session.correctCount * pointsPerHit(sub);
    const duration = Math.max(1, Math.min(7200, Math.round(durationSeconds)));

    // The server only accepts a score its progress ledger already covers, so the
    // last ping has to land before the result is claimed.
    await roundProgress.flush(roundToken);

    const body = {
        username: name,
        level,
        score,
        correct_count: session.correctCount,
        duration,
        duration_seconds: duration,
        round_token: roundToken,
        result_token: generateResultToken(),
    };

    submitInFlight = true;
    setSubmitError('');
    try {
        const { response, data } = await sendFreeGameRequest({
            url: LEADERBOARD_ENDPOINT,
            playTokens,
            fields: () => body,
        });

        if (response?.ok && data && data.ok && Array.isArray(data.rankings)) {
            renderLeaderboard(data.rankings);
            applyPersonalBest(data.personal_best || null);
            setNewRecordText(Boolean(data.updated) && score > previousBestScore);
            submitLocked = true;
        } else {
            const refusal = usernameRefusal(response?.status, data);
            if (refusal) {
                serverRefusedNames.set(name, refusal);
                showNameForbidden(name);
            }
            setSubmitError(refusal ? nameRefusalText(name) : tr('scoreNotSaved', ''));
        }
    } catch (e) {
        setSubmitError(tr('scoreNotSaved', ''));
    } finally {
        if (mentalRoundToken === roundToken) mentalRoundToken = '';
        submitInFlight = false;
    }
}

// ---------------------------------------------------------------------------
// Zoom + fullscreen.
//
// The shell measures, the stage scales, nothing else moves. --game-scale is
// fit-to-shell times the user's zoom, and the zoom ceiling is recomputed from
// whatever headroom the fit left over, so zooming in can never push the board
// past the shell it lives in. Mirrors baraban's board fitter.
// ---------------------------------------------------------------------------
const ZOOM = Object.freeze({ min: 60, max: 150, fullscreenMax: 220, step: 10 });

let zoomMaxPercent = ZOOM.max;
let fitScheduled = false;
// The session zoom, held apart from settings.zoomPercent on purpose: saveSettings()
// serialises the whole settings object, so storing it here would persist a fitted
// (or fullscreen-era) value as the player's own preference.
let autoFitZoom = null;

function isFlowLayout() {
    if (!appRoot) return true;
    return window.getComputedStyle(appRoot).getPropertyValue('--ma-flow').trim() === '1';
}

function effectiveZoomPercent() {
    return autoFitZoom ?? settings.zoomPercent;
}

// Only a player who has never moved the zoom gets the fit handed to them; below
// the flow breakpoint nothing scales, so an override there would label a board
// that never changed size.
function armAutoFitZoom() {
    if (isFlowLayout()) return;
    if (settings.zoomPercent !== DEFAULT_SETTINGS.zoomPercent) return;
    autoFitZoom = zoomMaxPercent;
}

function clearAutoFitZoom() {
    autoFitZoom = null;
}

function fitStage() {
    if (!shellEl || !stage) return;

    // Phones run the fluid flow board: scaling a 1000px canvas onto a 360px
    // screen would leave the keypad untappable, which is what flow removes.
    if (stage.hidden || isFlowLayout()) {
        stage.style.setProperty('--game-scale', '1');
        setStageMargin('0px');
        zoomMaxPercent = ZOOM.max;
        clearAutoFitZoom();
        updateZoomControls();
        return;
    }

    const shellStyle = window.getComputedStyle(shellEl);
    const padX = parseFloat(shellStyle.paddingLeft || '0') + parseFloat(shellStyle.paddingRight || '0');
    const padY = parseFloat(shellStyle.paddingTop || '0') + parseFloat(shellStyle.paddingBottom || '0');
    const availW = Math.max(0, shellEl.clientWidth - padX);
    const availH = Math.max(0, shellEl.clientHeight - padY);
    // offsetWidth/offsetHeight report the untransformed layout box, so the
    // intrinsic canvas can be measured without first resetting --game-scale --
    // which would restart the transition on every fit.
    const measured = boardEl || stage;
    const baseW = measured.offsetWidth || 1;
    const baseH = measured.offsetHeight || 1;

    const maxFitScale = Math.min(availW / baseW, availH / baseH);
    const fitScale = Math.min(maxFitScale, 1);
    const headroomPercent = Math.floor((maxFitScale / Math.max(fitScale, 0.0001)) * 100 + 0.0001);
    const ceiling = document.fullscreenElement ? ZOOM.fullscreenMax : ZOOM.max;
    zoomMaxPercent = Math.max(ZOOM.min, Math.min(ceiling, headroomPercent));

    if (autoFitZoom !== null) {
        // Snapped down to the manual step, and never above the containment ceiling.
        autoFitZoom = Math.max(ZOOM.min, Math.floor(zoomMaxPercent / ZOOM.step) * ZOOM.step);
    } else {
        const clamped = Math.min(zoomMaxPercent, Math.max(ZOOM.min, settings.zoomPercent));
        if (clamped !== settings.zoomPercent) {
            settings.zoomPercent = clamped;
            saveSettings();
        }
    }

    const finalScale = fitScale * (effectiveZoomPercent() / 100);
    stage.style.setProperty('--game-scale', finalScale.toFixed(4));
    // A scaled element keeps its unscaled layout box, which would leave the shell
    // centring the design height instead of what is actually drawn. Trimming the
    // difference makes the visual box the layout box.
    setStageMargin(`${Math.round(baseH * (finalScale - 1))}px`);
    updateZoomControls();
}

// The stage lives inside the observed shell, so an unconditional write re-sizes the
// box that triggered the fit. Writing only a changed value lets the loop settle.
function setStageMargin(value) {
    if (stage && stage.style.marginBottom !== value) {
        stage.style.marginBottom = value;
    }
}

// Coalesces the observer's notifications into one fit per frame, which is what keeps
// a layout-triggered resize from re-entering the callback that caused it.
function scheduleFit() {
    if (fitScheduled) return;
    fitScheduled = true;
    requestAnimationFrame(() => {
        fitScheduled = false;
        fitStage();
    });
}

function setLabelNum(label, text) {
    if (label) label.textContent = text;
}

function updateZoomControls() {
    const percent = effectiveZoomPercent();
    setLabelNum(zoomLabel, `${percent}%`);
    if (zoomOutBtn) zoomOutBtn.disabled = percent <= ZOOM.min;
    if (zoomInBtn) zoomInBtn.disabled = percent >= zoomMaxPercent;
}

// A percent above the windowed ceiling is only reachable in fullscreen; it is
// persisted anyway and clamped back by loadSettings on the next visit.
function setZoom(percent) {
    // The fitted value was never stored, so the first manual press has to claim
    // the control even when it lands on the same number.
    const wasAutoFit = autoFitZoom !== null;
    clearAutoFitZoom();
    const next = Math.min(zoomMaxPercent, Math.max(ZOOM.min, Math.round(percent / ZOOM.step) * ZOOM.step));
    if (next === settings.zoomPercent && !wasAutoFit) {
        updateZoomControls();
        return;
    }
    settings.zoomPercent = next;
    saveSettings();
    fitStage();
}

// The only reset control returns to the fit, not to a literal 100%, so it does
// not fight the size the session opened at.
function resetZoom() {
    settings.zoomPercent = DEFAULT_SETTINGS.zoomPercent;
    saveSettings();
    armAutoFitZoom();
    fitStage();
}

// ---- Volume stepper (gear group, same interaction pattern as zoom) ----
function updateVolumeControls() {
    setLabelNum(volLabel, `${settings.volumePercent}%`);
    if (volDownBtn) volDownBtn.disabled = settings.volumePercent <= 0;
    if (volUpBtn) volUpBtn.disabled = settings.volumePercent >= 100;
    applyAudioVolume();
}

function setVolume(percent) {
    settings.volumePercent = Math.min(100, Math.max(0, Math.round(percent / 10) * 10));
    updateVolumeControls();
    saveSettings();
}

// Auto-enter card fullscreen on Boshlash. Must run inside the click gesture
// (before any await), and is fully guarded: if the browser denies it the game
// still starts normally.
function requestCardFullscreen() {
    if (document.fullscreenElement) return;
    const target = fullscreenTarget;
    if (!target || typeof target.requestFullscreen !== 'function') return;
    try {
        const result = target.requestFullscreen();
        if (result && typeof result.catch === 'function') result.catch(() => {});
    } catch (e) { /* game still starts */ }
}

// ---- Sound quick-toggle (two-way synced with the #ma-sound settings checkbox) ----
function syncSoundButton() {
    if (!soundToggleBtn) return;
    const on = !!settings.soundEnabled;
    soundToggleBtn.setAttribute('data-sound-state', on ? 'on' : 'off');
    const label = on ? tr('soundOn', 'Sound on') : tr('soundOff', 'Sound off');
    soundToggleBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    soundToggleBtn.setAttribute('aria-label', label);
    soundToggleBtn.setAttribute('title', label);
}

function setSoundEnabled(enabled) {
    settings.soundEnabled = !!enabled;
    // The toolbar toggle mutes/unmutes ALL audio. Pause music on mute (keeping
    // musicWanted so unmuting mid-session resumes it); resume on unmute.
    if (settings.soundEnabled) {
        startMusicPlayback();
    } else {
        try {
            music.pause();
            sounds.intro.pause();
        } catch (e) { /* ignore */ }
    }
    syncSoundButton();
    saveSettings();
}

function wireViewControls() {
    // Sound quick-toggle
    soundToggleBtn?.addEventListener('click', () => setSoundEnabled(!settings.soundEnabled));
    syncSoundButton();

    // Volume stepper (shares the gear group with zoom)
    volDownBtn?.addEventListener('click', () => setVolume(settings.volumePercent - 10));
    volUpBtn?.addEventListener('click', () => setVolume(settings.volumePercent + 10));

    // Zoom controls (unchanged logic)
    zoomOutBtn?.addEventListener('click', () => setZoom(effectiveZoomPercent() - 10));
    zoomInBtn?.addEventListener('click', () => setZoom(effectiveZoomPercent() + 10));
    zoomLabel?.addEventListener('dblclick', () => resetZoom());

    initViewControls({
        controls: viewControls,
        toggle: viewSettingsBtn,
        panel: zoomGroup,
        fullscreenButton: fullscreenBtn,
        fullscreenTarget,
        labels: { enter: tr('fullscreenEnter', 'Full screen'), exit: tr('fullscreenExit', 'Exit full screen') },
        onFullscreenChange: fitStage,
    });
}

// ---------------------------------------------------------------------------
// Answer input wiring.
// ---------------------------------------------------------------------------
function sanitizeAnswerInput() {
    answerInput.value = String(answerInput.value || '').replace(/[^0-9]/g, '');
}

function pressKey(key) {
    if (!pendingAnswerResolve) return;
    if (key === 'ok') {
        submitTypedAnswer();
        return;
    }
    if (key === 'del') {
        answerInput.value = String(answerInput.value || '').slice(0, -1);
        return;
    }
    answerInput.value = String(answerInput.value || '') + key;
}

function wireAnswerControls() {
    keypad?.querySelectorAll('.ma-key').forEach((btn) => {
        btn.addEventListener('click', () => pressKey(btn.dataset.key));
    });

    answerInput?.addEventListener('input', sanitizeAnswerInput);
    answerInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            if (!event.repeat) submitTypedAnswer();
        }
    });
}

// ---------------------------------------------------------------------------
// Name / leaderboard (colors/memory scaffolding).
// ---------------------------------------------------------------------------
function getPlayerName() {
    return playerNameValue;
}

function draftPlayerName() {
    return nameInput ? nameInput.value.trim() : playerNameValue;
}

function setPlayerName(name) {
    playerNameValue = String(name || '').trim();
    persistPlayerName(playerNameValue);
    if (nameInput) nameInput.value = playerNameValue;
    if (playerDisplayName) {
        playerDisplayName.textContent = playerNameValue || tr('namePlaceholder', 'Enter your name');
        playerDisplayName.classList.toggle('is-placeholder', playerNameValue === '');
    }
}

function normalizeForFilter(value) {
    const raw = String(value || '').toLowerCase();
    const spaced = raw.replace(/[^\p{L}\p{N}]+/gu, ' ').replace(/\s+/g, ' ').trim();
    if (!spaced) return { spaced: '', compact: '', tokens: [] };
    return { spaced, compact: spaced.replace(/ /g, ''), tokens: spaced.split(' ') };
}

function extractBadWords(payload) {
    if (!Array.isArray(payload)) return [];
    return payload
        .map((item) => (item && typeof item === 'object' ? String(item.word || '') : String(item || '')))
        .map((word) => word.trim())
        .filter((word) => word !== '');
}

function loadBadWords() {
    if (Array.isArray(badWordsList)) return Promise.resolve(badWordsList);
    if (badWordsLoading) return badWordsLoading;
    badWordsLoading = fetch(BAD_WORDS_ENDPOINT, { cache: 'no-store', credentials: 'same-origin' })
        .then((res) => (res.ok ? res.json() : null))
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

function openNameModal({ focusInput = true } = {}) {
    if (!nameModal) return;
    if (nameModalTitle) {
        nameModalTitle.textContent = playerNameValue
            ? tr('editName', 'Edit name')
            : tr('setName', 'Player name');
    }
    if (nameInput) nameInput.value = playerNameValue;
    clearNameHint();
    nameModalUi?.openModal();
    loadBadWords().then(() => updateNameState(draftPlayerName()));
    if (focusInput) {
        window.setTimeout(() => {
            nameInput?.focus();
            nameInput?.select();
        }, 0);
    }
}

function closeNameModal({ restoreFocus = true, clearPending = true } = {}) {
    if (!nameModal) return;
    nameModalUi?.closeModal({ restoreFocus });
    if (nameInput) nameInput.value = playerNameValue;
    clearNameHint();
    if (clearPending) pendingAutoStart = false;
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
    if (changed) loadLeaderboard();
    // Resuming inside the save button's own click is what keeps the fullscreen
    // request and the intro jingle on a live user gesture.
    if (pendingAutoStart) {
        pendingAutoStart = false;
        startGame();
    }
    return true;
}

// A guest's personal best is resolved from their session on the server, so the
// name never travels in the query string — answering for an arbitrary name made
// the endpoint a score oracle over first names.
function buildLeaderboardUrl() {
    return new URL(LEADERBOARD_ENDPOINT, window.location.origin).toString();
}

function renderLeaderboard(items) {
    const list = $('leaderboard-list');
    const empty = $('leaderboard-empty');
    const status = $('leaderboard-status');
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
        metaEl.textContent = formatText(tr('leaderboardLevel', 'Level :level'), { level: parseInt(item.level || 0, 10) });
        nameWrap.appendChild(nameEl);
        nameWrap.appendChild(metaEl);

        left.appendChild(rankEl);
        left.appendChild(nameWrap);

        const scoreWrap = document.createElement('div');
        scoreWrap.className = 'leaderboard-score';
        const countEl = document.createElement('div');
        countEl.className = 'count';
        countEl.textContent = item.score ?? item.count ?? 0;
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

function applyPersonalBest(entry) {
    serverBest = entry && typeof entry === 'object'
        ? {
            username: String(entry.username || ''),
            level: Number(entry.level || 0),
            score: Number(entry.score || 0),
            time: Number(entry.time || 0),
        }
        : null;
    updateHighScoreDisplay();
}

function applyLeaderboardSnapshot(snapshot) {
    const status = $('leaderboard-status');
    if (!snapshot || typeof snapshot !== 'object') return false;
    if (status) {
        status.textContent = '';
        status.classList.add('hidden');
    }
    renderLeaderboard(snapshot.rankings || []);
    applyPersonalBest(snapshot.personal_best || null);
    return true;
}

async function loadLeaderboard() {
    const status = $('leaderboard-status');
    const empty = $('leaderboard-empty');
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
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': CSRF_VALUE,
            },
        });
        if (!res.ok) throw new Error(`Leaderboard request failed with ${res.status}`);
        const data = safeJsonParse(await res.text());
        if (data && Array.isArray(data.rankings)) {
            renderLeaderboard(data.rankings);
            applyPersonalBest(data.personal_best || null);
        } else if (status) {
            status.textContent = tr('leaderboardFailed', 'Could not load the leaderboard.');
        }
    } catch (e) {
        if (status) status.textContent = tr('leaderboardFailed', 'Could not load the leaderboard.');
    }
}

function initLeaderboard() {
    const accountName = String(CURRENT_USER_NAME || '').trim();

    if (accountName) {
        // The board publishes a signed-in player under their account name, so a
        // local nickname must not override it here either — an editor would
        // promise something the server ignores.
        playerNameValue = accountName;
        if (nameInput) nameInput.value = accountName;
        if (playerDisplayName) {
            playerDisplayName.textContent = accountName;
            playerDisplayName.classList.remove('is-placeholder');
        }
        if (editNameBtn) {
            editNameBtn.disabled = true;
            editNameBtn.removeAttribute('aria-haspopup');
            editNameBtn.removeAttribute('aria-controls');
        }
    } else if (readStoredPlayerName()) {
        setPlayerName(readStoredPlayerName());
    } else if (playerDisplayName) {
        playerDisplayName.textContent = tr('namePlaceholder', 'Enter your name');
        playerDisplayName.classList.add('is-placeholder');
    }
    if (nameInput) {
        nameInput.addEventListener('input', () => updateNameState(nameInput.value));
    }
    if (!applyLeaderboardSnapshot(INITIAL_LEADERBOARD)) loadLeaderboard();
}

// ---------------------------------------------------------------------------
// Security (devtools) — gated by securityEnabled, mirrors colors/memory.
// ---------------------------------------------------------------------------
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
            onDevToolsDetected();
            return false;
        }
    }, true);

}

function onDevToolsDetected(reason = 'unknown') {
    if (devtoolsDetected) return;
    devtoolsDetected = true;
    abortRun();
    showSettings();
    const msg = tr('devtoolsPaused', 'Developer tools detected. Game paused.');
    setStartHint(msg);
    try {
        alert(msg);
    } catch (e) { /* ignore */ }
    setTimeout(() => {
        devtoolsDetected = false;
        clearStartHint();
    }, 1500);
}

// ---------------------------------------------------------------------------
// Bootstrap.
// ---------------------------------------------------------------------------
function init() {
    passedStages = loadPassedStages();
    settings = loadSettings();

    pageUi = initFreeGamePage({
        rootSelector: '[data-free-game-page]',
        modalSelector: '#modal',
        lockBody: true,
        onCloseRequest: () => backToSettings(),
    });
    nameModalUi = initFreeGamePage({
        rootSelector: null,
        modalSelector: '#name-modal',
        lockBody: true,
        onCloseRequest: () => closeNameModal(),
    });
    leaderboardModalUi = initFreeGamePage({
        rootSelector: null,
        modalSelector: '#leaderboard-modal',
        lockBody: true,
        onCloseRequest: () => closeLeaderboardModal(),
    });

    applySettingsToUi();
    setCustomOpen(settings.stage === null);
    wireSettingsControls();
    if (loadAbacusActive()) {
        setAbacusMode(true);
        applySettingsToUi();
    }
    wireAnswerControls();
    wireAdvanceControls();
    wireViewControls();

    startBtn?.addEventListener('click', startGame);
    $('ma-again-btn')?.addEventListener('click', playAgain);
    $('ma-next-stage-btn')?.addEventListener('click', playNextStage);
    $('ma-to-settings-btn')?.addEventListener('click', backToSettings);

    trophyBtn?.addEventListener('click', openLeaderboardModal);
    summaryLeaderboardBtn?.addEventListener('click', openLeaderboardFromSummary);

    abortControl?.addEventListener('click', () => backToSettings());

    editNameBtn?.addEventListener('click', () => openNameModal());
    nameSaveBtn?.addEventListener('click', () => savePlayerName());
    nameModalCloseButtons.forEach((btn) => btn.addEventListener('click', () => closeNameModal()));
    nameModal?.addEventListener('click', (event) => {
        if (event.target === nameModal) closeNameModal();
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

    // The shell is the measured box, so observe it rather than the window: it
    // also changes on rotation, on the consent banner dismissal and when the
    // browser chrome collapses, none of which fire a useful resize.
    if (typeof ResizeObserver !== 'undefined' && shellEl) {
        new ResizeObserver(scheduleFit).observe(shellEl);
    } else {
        window.addEventListener('resize', scheduleFit);
    }

    if (typeof ResizeObserver !== 'undefined' && footEl && appRoot) {
        new ResizeObserver(() => {
            appRoot.style.setProperty('--ma-foot-reserve', `${Math.ceil(footEl.getBoundingClientRect().height)}px`);
        }).observe(footEl);
    }

    updateHighScoreDisplay();
    initLeaderboard();
    showSettings();
    updateVolumeControls();
    fitStage();

    if (FREE_GAME_CONFIG.securityEnabled === true) setupSecurityMeasures();
}

init();

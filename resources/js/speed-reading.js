import '../css/speed-reading.css';
import {SPEAK_FAILED, createBoardSpeech} from './speech/board-speech.js';
import {isCsrfMismatch, sendWithCsrfRetry} from './lib/csrf-session.js';
import {bindPressFeedback} from './lib/press-feedback.js';
import {createResultWindow} from './lib/result-window.js';
import speechWorkletUrl from './speech/pcm-worklet.js?url';

const FONT_SCALES = [0.85, 1, 1.15, 1.35, 1.6];
const FONT_STORAGE_KEY = 'edugames:speed-reading:font-step';
const SOUND_STORAGE_KEY = 'edugames:speed-reading:sound';
const DEFAULT_FONT_STEP = 1;
// A transport failure, an expired page, a validation refusal and a throttle all answer
// before the run is spent, so the reader can hand the same reading in again. The one 422
// raised after the spend names itself, and that reading is over.
const RECOVERABLE_SUBMIT_STATUSES = [0, 419, 422, 429];
const isResendable = (status) => RECOVERABLE_SUBMIT_STATUSES.includes(status) || status >= 500;
const SPENT_RUN_CODE = 'reading_run_too_long';
const SCROLL_BAND = 0.6;
const SCROLL_EVERY_WORDS = 3;
const COUNTDOWN_FROM = 3;
const COUNTDOWN_STEP_MS = 800;
const GO_HOLD_MS = 500;
const CLOCK_TIMEOUT_MS = 3000;
const CLOCK_ATTEMPTS = 2;
const SPEECH_UNAVAILABLE = 'speech_unavailable';
const RUN_END = { ready_ms: 5000, confirm_ms: 1000, quiet_ms: 2000, missing_words: 2, last_result_ms: 1500 };

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const requestJson = async (method, url, body, options) => {
    let response;

    try {
        response = await fetch(url, {
            ...(options || {}),
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            credentials: 'same-origin',
            body: JSON.stringify(body || {}),
        });
    } catch (error) {
        // A dropped connection rejects the call; the page states it in its own words.
        return { ok: false, status: 0, payload: null };
    }

    let payload = null;

    try {
        payload = await response.json();
    } catch (error) {
        payload = null;
    }

    return { ok: response.ok, status: response.status, payload };
};

const clockLabel = (seconds) => {
    const safe = Math.max(0, Math.round(seconds));

    return `${Math.floor(safe / 60)}:${String(safe % 60).padStart(2, '0')}`;
};

const postJson = (url, body, options) => requestJson('POST', url, body, options);

// Signing in again in another tab changes the session's token under an open board.
const sendInSession = (method, url, body) => sendWithCsrfRetry(async () => {
    const answer = await requestJson(method, url, body);

    return { ...answer, csrfMismatch: isCsrfMismatch(answer, answer.payload || {}) };
});

// A refusal the application wrote carries its code or its field errors; anything else is
// the framework's own English.
const explanation = (payload) => ((payload?.code || payload?.errors) && payload.message) || '';

const readStoredFontStep = () => {
    try {
        const stored = Number.parseInt(window.localStorage?.getItem(FONT_STORAGE_KEY) ?? '', 10);

        return Number.isInteger(stored) && stored >= 0 && stored < FONT_SCALES.length ? stored : DEFAULT_FONT_STEP;
    } catch (error) {
        return DEFAULT_FONT_STEP;
    }
};

const readStoredSound = () => {
    try {
        return window.localStorage?.getItem(SOUND_STORAGE_KEY) !== '0';
    } catch (error) {
        return true;
    }
};

const writeStoredSound = (on) => {
    try {
        window.localStorage?.setItem(SOUND_STORAGE_KEY, on ? '1' : '0');
    } catch (error) {
        // A private window refuses the write; the choice still holds for this reading.
    }
};

const writeStoredFontStep = (step) => {
    try {
        window.localStorage?.setItem(FONT_STORAGE_KEY, String(step));
    } catch (error) {
        // A private window refuses the write; the size still applies to this reading.
    }
};

window.speedReadingBoard = (config = {}) => ({
    // ready → countdown → opening → running → closing → finished; the modal owns `ready`,
    // only a read-aloud run opens and closes, and `review` corrects a finished result.
    phase: 'ready',
    prepareOpen: true,
    preparing: false,
    exitOpen: false,
    restartOpen: false,
    durations: Array.isArray(config.durations) && config.durations.length > 0 ? config.durations : [30, 60, 120, 180],
    durationSeconds: 0,
    readerName: '',
    countdownLabel: '',
    countdownGo: false,
    remaining: 0,
    deadline: 0,
    cursor: 0,
    marks: {},
    result: null,
    resultOpen: false,
    resultWindow: null,
    failure: '',
    handIn: {},
    savedMarks: {},
    chosenMarks: {},
    saveFailure: '',
    page: null,
    clockEnd: null,
    clockLost: false,
    heardText: '',
    hearing: false,
    endCause: '',
    endTimer: 0,
    settleSpeech: null,
    message: '',
    starting: false,
    saving: false,
    playToken: '',
    fontStep: DEFAULT_FONT_STEP,
    soundOn: true,
    isFullscreen: false,
    sounds: {},
    wordTotal: Number.isInteger(config.wordTotal) ? config.wordTotal : 0,
    readAloudState: typeof config.readAloudState === 'string' ? config.readAloudState : 'absent',
    readAloudChosen: false,
    effectiveMode: 'tap',
    capturing: false,
    micOff: false,
    refusal: '',
    micRefusedHere: false,
    claimedRun: false,
    reviewState: 'correct',
    messageTone: 'warning',
    speaking: '',
    speakingIndex: -1,
    speakingRequest: -1,
    speech: null,
    scrolledAt: 0,
    ticker: 0,
    countdownTimer: 0,
    fullscreenListener: null,

    init() {
        // `$el` names the element a handler was called from: inside a dialog, or in an
        // answer of the speech service, the passage cannot be found from it.
        this.page = this.$el;
        this.chooseDuration(this.durations[0]);
        this.fontStep = readStoredFontStep();
        this.soundOn = readStoredSound();
        this.fullscreenListener = () => {
            this.isFullscreen = Boolean(document.fullscreenElement);
        };
        document.addEventListener('fullscreenchange', this.fullscreenListener);
        this.publishControlsHeight();
        bindPressFeedback(this.$el?.querySelector('.sread-text'), '.sread-word');
    },

    publishControlsHeight() {
        const strip = this.$el?.querySelector('.sread-controls');

        if (! strip || typeof ResizeObserver === 'undefined') {
            return;
        }

        const publish = () => document.documentElement.style.setProperty('--sread-controls-height', `${Math.ceil(strip.getBoundingClientRect().height)}px`);

        publish();
        this.controlsObserver = new ResizeObserver(publish);
        // The strip grows by padding, not by content, when the consent notice stands:
        // a content-box observation never fires for it.
        this.controlsObserver.observe(strip, { box: 'border-box' });
    },

    get running() {
        return this.phase === 'running';
    },

    get readAloudOffered() {
        return this.readAloudState !== 'absent';
    },

    get readAloudLocked() {
        return this.readAloudState === 'locked';
    },

    get readAloudSpent() {
        return this.readAloudState === 'spent';
    },

    get readAloudAvailable() {
        return this.readAloudState === 'open' && ! this.micRefusedHere;
    },

    get readAloudRun() {
        return this.effectiveMode === 'read_aloud';
    },

    get reviewing() {
        return this.phase === 'review';
    },

    get unsent() {
        return this.failure === 'unsent';
    },

    get busy() {
        return ['countdown', 'opening', 'running', 'closing', 'review'].includes(this.phase);
    },

    get finishing() {
        return this.phase === 'closing' || (this.phase === 'finished' && this.saving);
    },

    get canCorrect() {
        return this.readAloudRun && Boolean(this.result?.probe_id);
    },

    get runEnd() {
        return { ...RUN_END, ...(config.speech?.run_end || {}) };
    },

    get markedCount() {
        return Object.keys(this.marks).length;
    },

    get errorCount() {
        return Object.values(this.marks).filter((mark) => mark.state === 'error').length;
    },

    get fontScale() {
        return FONT_SCALES[this.fontStep] ?? 1;
    },

    get canShrinkFont() {
        return this.fontStep > 0;
    },

    get canGrowFont() {
        return this.fontStep < FONT_SCALES.length - 1;
    },

    get remainingLabel() {
        return clockLabel(this.remaining);
    },

    get lowTime() {
        return this.phase === 'running' && this.remaining <= 10;
    },

    toggleSound() {
        this.soundOn = ! this.soundOn;
        writeStoredSound(this.soundOn);
    },

    /**
     * The clips are built and unlocked inside the click that starts the reading:
     * iOS keeps the gate on an element first played in a later task.
     */
    unlockSounds() {
        if (! config.soundBase) {
            return;
        }

        for (const name of ['intro', 'puntos', 'fallo', 'game_over']) {
            if (this.sounds[name]) {
                continue;
            }

            const clip = new Audio(`${config.soundBase}/${name}.mp3`);
            clip.volume = 0.6;
            clip.muted = true;
            this.sounds[name] = clip;
            clip.play().then(() => {
                clip.pause();
                clip.currentTime = 0;
                clip.muted = false;
            }).catch(() => {
                clip.muted = false;
            });
        }
    },

    play(name) {
        if (! this.soundOn || ! config.soundBase) {
            return;
        }

        let clip = this.sounds[name];

        if (! clip) {
            clip = new Audio(`${config.soundBase}/${name}.mp3`);
            clip.volume = 0.6;
            this.sounds[name] = clip;
        }

        clip.currentTime = 0;
        clip.play().catch(() => {});
    },

    shrinkFont() {
        if (! this.canShrinkFont) {
            return;
        }

        this.fontStep -= 1;
        writeStoredFontStep(this.fontStep);
    },

    growFont() {
        if (! this.canGrowFont) {
            return;
        }

        this.fontStep += 1;
        writeStoredFontStep(this.fontStep);
    },

    async toggleFullscreen() {
        try {
            if (document.fullscreenElement) {
                await document.exitFullscreen();

                return;
            }

            await document.documentElement.requestFullscreen();
        } catch (error) {
            // The browser refused the request; the reading continues windowed.
        }
    },

    chooseDuration(seconds) {
        this.durationSeconds = seconds;
        // The bar shows the reading it is about to time, not a zero.
        this.remaining = seconds;
    },

    isChosenDuration(seconds) {
        return this.durationSeconds === seconds;
    },

    chooseMode(mode) {
        if (mode !== 'read_aloud') {
            this.readAloudChosen = false;

            return;
        }

        if (this.readAloudSpent) {
            return;
        }

        if (this.readAloudLocked) {
            const pricing = config.speech?.pricing_url || '';

            if (pricing !== '') {
                window.location.assign(pricing);
            }

            return;
        }

        if (this.micRefusedHere) {
            return;
        }

        this.readAloudChosen = this.readAloudOffered;
    },

    openPrepare() {
        if (this.busy || this.saving) {
            return;
        }

        if (this.unsent) {
            this.restartOpen = true;

            return;
        }

        this.resetRun();
        this.prepareOpen = true;
    },

    cancelPrepare() {
        if (! this.prepareOpen) {
            return;
        }

        this.prepareOpen = false;
        this.preparing = false;
        this.abandonSpeech();
    },

    resetRun() {
        this.stopTicker();
        this.stopCountdown();
        this.clearEnd();
        this.abandonSpeech();
        this.phase = 'ready';
        this.cursor = 0;
        this.marks = {};
        this.result = null;
        this.resultOpen = false;
        this.failure = '';
        this.handIn = {};
        this.savedMarks = {};
        this.chosenMarks = {};
        this.saveFailure = '';
        this.clockEnd = null;
        this.clockLost = false;
        this.heardText = '';
        this.setMessage('');
        this.playToken = '';
        this.saving = false;
        this.starting = false;
        this.effectiveMode = 'tap';
        this.micOff = false;
        this.refusal = '';
        this.claimedRun = false;
        this.reviewState = 'correct';
        this.scrolledAt = 0;
        this.chooseDuration(this.durationSeconds);
    },

    async confirmPrepare() {
        if (this.busy || this.preparing) {
            return;
        }

        this.unlockSounds();

        if (this.readAloudChosen && this.readAloudAvailable) {
            // Before the clock, not after it: a permission prompt that opens while the
            // reading runs costs the child the seconds it is shown for, and a run stopped
            // during the prompt would have left the microphone open behind it.
            this.preparing = true;
            this.buildSpeech();
            this.refusal = '';
            const speech = this.speech;
            const acquired = await speech.acquire();

            // The dialog was closed while the browser was asking.
            if (this.speech !== speech) {
                return;
            }

            this.preparing = false;

            if (! acquired) {
                return;
            }
        }

        this.prepareOpen = false;
        this.runCountdown();
    },

    runCountdown() {
        this.phase = 'countdown';
        this.countdownGo = false;
        let value = COUNTDOWN_FROM;
        this.countdownLabel = String(value);

        this.countdownTimer = window.setInterval(() => {
            value -= 1;

            if (value > 0) {
                this.countdownLabel = String(value);

                return;
            }

            this.stopCountdown();
            this.countdownGo = true;
            this.countdownLabel = config.messages?.go || '';
            this.countdownTimer = window.setTimeout(() => {
                this.countdownTimer = 0;
                this.countdownLabel = '';
                this.countdownGo = false;
                this.play('intro');
                this.beginRun();
            }, GO_HOLD_MS);
        }, COUNTDOWN_STEP_MS);
    },

    stopCountdown() {
        if (this.countdownTimer) {
            window.clearInterval(this.countdownTimer);
            window.clearTimeout(this.countdownTimer);
            this.countdownTimer = 0;
        }
    },

    async beginRun() {
        if (this.starting || (this.phase !== 'ready' && this.phase !== 'countdown')) {
            return;
        }

        const readAloud = this.readAloudChosen && this.readAloudAvailable;
        this.starting = true;
        this.setMessage('');
        // The mode is declared before the clock, and the server stores it with the token:
        // the submit cannot restate it afterwards.
        const { ok, payload } = await sendInSession('POST', config.startUrl, {
            marking_mode: readAloud ? 'read_aloud' : 'tap',
            duration: this.durationSeconds,
        });
        this.starting = false;

        if (! ok || ! payload?.data?.play_token) {
            this.refuseStart(explanation(payload));

            return;
        }

        this.playToken = payload.data.play_token;
        this.marks = {};
        this.cursor = 0;
        this.result = null;
        this.clockEnd = null;
        this.clockLost = false;

        // The server's clock starts again once somebody listens, whether the microphone
        // answered or the reading fell back to tapping: the wait is nobody's reading time.
        if (readAloud) {
            this.phase = 'opening';
            await this.openSpeech();
            const begun = this.phase === 'opening' && await this.sendClock('begin');

            if (this.phase !== 'opening') {
                this.releaseSpeechRun();
                this.abandonSpeech();
                this.effectiveMode = 'tap';

                return;
            }

            if (! begun) {
                this.releaseSpeechRun();
                this.playToken = '';
                this.refuseStart('');

                return;
            }

            // The microphone can be refused while the start of the clock is on its way.
            if (this.readAloudRun && this.refusal !== '') {
                this.fallBackToTap(this.refusal);
            }
        }

        this.remaining = this.durationSeconds;
        this.deadline = Date.now() + this.durationSeconds * 1000;
        this.phase = 'running';
        this.ticker = window.setInterval(() => this.tick(), 250);
    },

    refuseStart(message) {
        this.phase = 'ready';
        this.prepareOpen = true;
        // The page notice sits under the dialog's dim, so the dialog states it too.
        this.setMessage(message || config.messages?.startFailed || '');
        // The microphone was acquired in the confirm click: no reading follows this
        // answer, so nothing may keep it open behind the dialog.
        this.abandonSpeech();
        this.effectiveMode = 'tap';
    },

    async sendClock(event) {
        const token = this.playToken;

        for (let attempt = 0; attempt < CLOCK_ATTEMPTS; attempt += 1) {
            const { ok } = await Promise.race([
                sendInSession('POST', config.clockUrl || '', { play_token: token, event }),
                new Promise((resolve) => {
                    window.setTimeout(() => resolve({ ok: false }), CLOCK_TIMEOUT_MS);
                }),
            ]);

            if (ok) {
                return true;
            }
        }

        return false;
    },

    // Asked once per reading: an end sent again later would be stored as the time read.
    endClock() {
        this.clockEnd ??= this.sendClock('end').then((sent) => {
            this.clockLost = ! sent;
        });

        return this.clockEnd;
    },

    waitForSpeech(limitMs) {
        this.settleSpeech?.(false);

        return new Promise((resolve) => {
            const settle = (answered) => {
                window.clearTimeout(timer);
                this.settleSpeech = null;
                resolve(answered);
            };
            const timer = window.setTimeout(() => settle(false), limitMs);
            this.settleSpeech = settle;
        });
    },

    tick() {
        if (this.phase !== 'running') {
            return;
        }

        // A background tab throttles the interval, so the clock is read from the
        // deadline rather than counted in ticks that may never have fired.
        this.remaining = Math.max(0, Math.ceil((this.deadline - Date.now()) / 1000));

        if (this.remaining === 0) {
            if (this.readAloudRun) {
                this.stopReading();

                return;
            }

            this.finish();
        }
    },

    async mintSpeechToken() {
        const holder = this.speech;
        const playToken = this.playToken;
        // The server takes the reader's one speech claim before it answers, and keeps it
        // when it could not issue a token: from here the run holds it.
        this.claimedRun = true;
        const { ok, payload } = await postJson(config.speech?.token_url || '', {
            passage: config.speech?.passage || '',
            play_token: playToken,
            language: config.speech?.language || '',
        });

        // The reading went on without the microphone while this was on its way: its claim
        // would refuse the reader's next run for the token's whole life.
        if (this.speech !== holder) {
            postJson(config.speech?.release_url || '', { play_token: playToken });

            return '';
        }

        if (! ok || typeof payload?.data?.token !== 'string') {
            throw Object.assign(new Error('mint'), { code: payload?.code || SPEECH_UNAVAILABLE });
        }

        return payload.data.token;
    },

    buildSpeech() {
        if (this.speech) {
            return;
        }

        this.speech = createBoardSpeech({
            words: config.words || [],
            speech: config.speech || {},
            moduleUrl: speechWorkletUrl,
            handlers: {
                onMarks: (marks, misses, cursor, heard) => this.applyHeard(marks, misses, cursor, heard),
                onReady: () => {
                    if (this.phase === 'opening') {
                        this.settleSpeech?.(true);
                    }
                },
                onFinal: () => {
                    if (this.phase === 'closing') {
                        this.settleSpeech?.(true);
                    }
                },
                onHearing: (open) => this.hearingChanged(open),
                onCapture: (open) => {
                    this.capturing = open;
                },
                onSpeaking: (word) => {
                    this.speaking = word;
                    this.speakingIndex = word === '' ? -1 : this.speakingRequest;
                },
                onRefused: (code) => this.speechRefused(code),
            },
        });
    },

    async openSpeech() {
        this.buildSpeech();
        this.effectiveMode = 'read_aloud';

        const ready = this.waitForSpeech(this.runEnd.ready_ms);

        this.speech.open(() => this.mintSpeechToken())
            .then((opened) => opened || this.settleSpeech?.(false))
            .catch(() => this.settleSpeech?.(false));

        if (! await ready) {
            this.fallBackToTap(this.refusal || SPEECH_UNAVAILABLE);
        }
    },

    fallBackToTap(refusal) {
        this.releaseSpeechRun();
        this.abandonSpeech();
        this.effectiveMode = 'tap';
        this.refusal = refusal;
        this.setMessage(this.refusalMessage(refusal));
    },

    speechRefused(code) {
        // The words are already on their way to the result: nothing is left to refuse.
        if (this.phase === 'closing') {
            this.settleSpeech?.(false);

            return;
        }

        this.refusal = String(code || '');
        this.setMessage(this.refusalMessage(this.refusal));

        // A word that could not be spoken says nothing about the microphone, which is
        // still open: the recording pill is the board's only true statement about it.
        if (this.refusal === SPEAK_FAILED) {
            return;
        }

        if (this.refusal === 'mic_denied' || this.refusal === 'mic_blocked_by_policy' || this.refusal === 'mic_absent') {
            this.micRefusedHere = true;
            this.readAloudChosen = false;
        }

        if (this.capturing || this.phase === 'running') {
            this.micOff = true;
        }

        this.capturing = false;

        if (this.phase === 'opening') {
            this.settleSpeech?.(false);
        }
    },

    // The tone belongs to the message, not to whatever refusal the board was last left
    // in: a save failure reads as a failure, and the review announcement stays neutral.
    setMessage(message, tone = 'warning') {
        this.message = message;
        this.messageTone = tone;
    },

    refusalMessage(code) {
        const specific = code === 'socket_lost' && this.markedCount === 0 ? '' : config.messages?.[`refusal_${code}`];
        const cause = specific || config.messages?.speechStopped || '';

        if (code === SPEAK_FAILED || cause === '') {
            return cause;
        }

        // A reading stays read-aloud to its end, so a tap during the run speaks the word
        // and marks nothing: the marks are corrected on the result. A refusal at run open
        // leaves the reading in tap mode with no Stop button, so only a still-live
        // read-aloud run names Stop.
        const stop = this.markedCount > 0 ? config.messages?.continueStop : config.messages?.continueRestart;
        const next = this.readAloudRun && this.phase === 'running' ? stop : config.messages?.continueTap;

        return next ? `${cause} ${next}` : cause;
    },

    applyHeard(marks, misses, cursor, { confirmed = false, heard = '' } = {}) {
        // Closing still takes them: the last words are often confirmed only after Stop.
        // A finished reading does not, because its marks may be the adult's by then.
        if (! this.readAloudRun || (this.phase !== 'running' && this.phase !== 'closing')) {
            return;
        }

        const next = {};

        // A word the tracker moved past without hearing it is a miscue the adult can see
        // and correct, not a gap the scorer silently reads as a word read correctly.
        (misses || []).forEach((index) => {
            next[index] = { index, state: 'error' };
        });

        marks.forEach((index) => {
            next[index] = { index, state: 'correct' };
        });

        this.marks = next;
        this.cursor = this.wordTotal > 0 ? Math.min(cursor, this.wordTotal - 1) : cursor;
        this.followCursor();
        this.watchEnd(cursor, confirmed, heard);
    },

    // The passage is the run's own end. The recognizer guesses ahead of what it confirms,
    // so a guess at the last word has to hold before it ends the reading; and a last word
    // nobody could make out ends it once the reader has stopped talking.
    watchEnd(cursor, confirmed, heard) {
        const changed = heard !== this.heardText;
        this.heardText = heard;

        if (this.phase !== 'running' || ! (this.wordTotal > 0)) {
            return;
        }

        const missing = this.wordTotal - cursor;

        if (missing <= 0) {
            if (confirmed) {
                this.stopReading();
            } else if (this.endCause !== 'complete') {
                this.armEnd('complete');
            }

            return;
        }

        if (cursor <= 0 || missing > this.runEnd.missing_words) {
            this.clearEnd();

            return;
        }

        if (changed || this.endCause !== 'quiet') {
            this.armEnd('quiet');
        }
    },

    armEnd(cause) {
        this.clearEnd();
        this.endCause = cause;

        if (cause === 'quiet' && ! this.hearing) {
            return;
        }

        this.endTimer = window.setTimeout(() => {
            this.endTimer = 0;
            this.stopReading();
        }, cause === 'quiet' ? this.runEnd.quiet_ms : this.runEnd.confirm_ms);
    },

    clearEnd() {
        if (this.endTimer) {
            window.clearTimeout(this.endTimer);
            this.endTimer = 0;
        }

        this.endCause = '';
    },

    hearingChanged(open) {
        this.hearing = open;

        if (this.endCause === 'quiet') {
            this.armEnd('quiet');
        }
    },

    followCursor() {
        const node = (this.page ?? this.$el)?.querySelector?.(`[data-sread-index="${this.cursor}"]`);
        const rect = node?.getBoundingClientRect?.();

        if (! rect) {
            return;
        }

        const height = window.innerHeight || 0;
        const margin = (height * (1 - SCROLL_BAND)) / 2;
        const outsideBand = rect.top < margin || rect.bottom > height - margin;
        const offScreen = rect.bottom < 0 || rect.top > height;

        if (! outsideBand) {
            return;
        }

        if (! offScreen && this.cursor - this.scrolledAt < SCROLL_EVERY_WORDS) {
            return;
        }

        this.scrolledAt = this.cursor;
        node.scrollIntoView?.({ block: 'center', behavior: this.reducedMotion ? 'auto' : 'smooth' });
    },

    get reducedMotion() {
        return Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);
    },

    async stopReading() {
        if (this.phase !== 'running') {
            return;
        }

        if (! this.readAloudRun) {
            await this.finish();

            return;
        }

        this.clearEnd();
        this.phase = 'closing';
        this.setMessage('');

        const ended = this.endClock();
        const last = this.waitForSpeech(this.runEnd.last_result_ms);

        if (! this.speech?.stop()) {
            this.settleSpeech?.(false);
        }

        this.capturing = false;
        this.releaseSpeechRun();
        await Promise.all([ended, last]);

        if (this.phase === 'closing') {
            await this.finish();
        }
    },

    releaseSpeechRun(keepalive = false) {
        const url = config.speech?.release_url || '';

        // Only a run that minted a token holds a claim. A tap-mode reading, a guest's
        // among them, has nothing to release and the route it would post to needs a
        // session. The claim is the board's own fact, not the session object's: `finish()`
        // drops the session before it reaches the branch that releases, so reading the
        // claim off that object left an abandoned reading holding the reader's next one.
        if (url === '' || this.playToken === '' || ! this.claimedRun) {
            return;
        }

        this.claimedRun = false;

        // The mint holds the claim for the token's whole life, so a reading that is
        // handed in later or not at all would refuse the reader's next one.
        postJson(url, { play_token: this.playToken }, keepalive ? { keepalive: true } : null);
    },

    abandonSpeech() {
        this.speech?.abandon();
        this.speech = null;
        this.capturing = false;
        this.speaking = '';
        this.speakingIndex = -1;
        this.speakingRequest = -1;
    },

    chooseReviewState(state) {
        if (state === 'correct' || state === 'error' || state === 'clear') {
            this.reviewState = state;
        }
    },

    isChosenReviewState(state) {
        return this.reviewState === state;
    },

    async speakWord(index) {
        const word = (config.words || [])[index];

        if (typeof word !== 'string' || word === '') {
            return;
        }

        // speak() clears the previous word first, and that empty announcement resets the
        // cue, so the index is handed to the handler rather than written before the call.
        this.speakingRequest = index;
        const spoke = await this.speech?.speak(word);

        // The service answers two short syntheses at a time for the whole site, so the
        // words just past this one are warmed one at a time rather than the passage in
        // one pass: the next tap then plays from the cache.
        if (spoke) {
            this.speech?.warm(index + 1);
        }
    },

    stateOf(index) {
        return this.marks[index]?.state || '';
    },

    isCurrent(index) {
        return this.phase === 'running' && index === this.cursor;
    },

    isStopped(index) {
        return this.phase === 'review' && index === this.cursor;
    },

    isSpeaking(index) {
        // The word that was tapped, not every place the passage repeats it.
        return this.speaking !== '' && this.speakingIndex === index;
    },

    // Only the word the reader is on answers a tap that writes a mark: a probe is a
    // sequence, so a click on a word further down the page would score every word between
    // as read. A read-aloud run writes no marks by tapping at all: the recognizer owns
    // them until the result is corrected, and then every word can be, the last ones that
    // nobody heard among them.
    isMarkable(index) {
        if (this.phase === 'review') {
            return this.readAloudRun && ! this.saving;
        }

        if (this.phase === 'running' && this.readAloudRun) {
            return false;
        }

        return this.isCurrent(index);
    },

    // Hearing a word is not scoring it, so the whole passage answers a tap while the
    // reading runs, not the few words around the cursor.
    isListenable(index) {
        if (this.phase !== 'running' || ! this.readAloudRun) {
            return false;
        }

        const word = (config.words || [])[index];

        return typeof word === 'string' && word !== '';
    },

    isTappable(index) {
        return this.isMarkable(index) || this.isListenable(index);
    },

    wordLabel(index, word) {
        const state = this.stateOf(index);

        if (state !== '') {
            return `${word} — ${config.messages?.[state] || state}`;
        }

        if (this.isSpeaking(index)) {
            return `${word} — ${config.messages?.speaking || ''}`.trim();
        }

        return this.isCurrent(index) ? `${word} — ${config.messages?.current || ''}`.trim() : word;
    },

    mark(index) {
        if (this.isListenable(index)) {
            this.speakWord(index);

            return;
        }

        if (! this.isMarkable(index)) {
            return;
        }

        if (this.phase === 'review') {
            this.writeReviewMark(index);

            return;
        }

        this.marks[index] = { index, state: 'correct' };
        this.play('puntos');
        this.advance();
    },

    // The index-addressed correction never moves the cursor. A word left open before the
    // last mark would be scored as read correctly, so it is shown as an error at once, and
    // is open again as soon as the mark behind it is taken back.
    writeReviewMark(index) {
        const chosen = { ...this.chosenMarks };

        if (this.reviewState === 'clear') {
            delete chosen[index];
        } else {
            chosen[index] = { index, state: this.reviewState };
        }

        this.chosenMarks = chosen;
        this.saveFailure = '';

        const marks = { ...chosen };
        const last = Object.keys(marks).reduce((furthest, key) => Math.max(furthest, Number(key)), -1);

        for (let position = 0; position < last; position += 1) {
            marks[position] ??= { index: position, state: 'error' };
        }

        this.marks = marks;
    },

    ignoreHeldKey(event) {
        if (event.repeat && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
        }
    },

    markError() {
        if (this.phase !== 'running') {
            return;
        }

        this.marks[this.cursor] = { index: this.cursor, state: 'error' };
        this.play('fallo');
        this.advance();
    },

    advance() {
        this.cursor += 1;

        if (this.wordTotal > 0 && this.cursor >= this.wordTotal) {
            this.finish();

            return;
        }

        this.$nextTick?.(() => this.focusCursor());
    },

    focusCursor() {
        const node = (this.page ?? this.$el)?.querySelector?.(`[data-sread-index="${this.cursor}"]`);

        // Marking disables the word that was just read, which drops focus to the body:
        // without this the next word is reachable only with a pointer.
        node?.focus?.({ preventScroll: true });
        node?.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
    },

    stopTicker() {
        if (this.ticker) {
            window.clearInterval(this.ticker);
            this.ticker = 0;
        }
    },

    async finish() {
        if ((this.phase !== 'running' && this.phase !== 'closing') || this.saving) {
            return;
        }

        this.stopTicker();

        // Read before abandonSpeech() drops the session, and sent only for a reading the
        // server itself recorded as read-aloud: on a tap run the submit refuses either.
        const transcript = this.readAloudRun ? (this.speech?.transcript || '') : '';
        const requestId = this.readAloudRun ? (this.speech?.requestId || '') : '';

        this.abandonSpeech();
        this.phase = 'finished';
        this.setMessage('');

        if (this.markedCount === 0) {
            this.releaseSpeechRun();
            this.playToken = '';

            if (this.readAloudRun) {
                this.failure = 'nothing_heard';
                this.setMessage((this.micOff ? config.messages?.nothingHeardLost : config.messages?.nothingHeard) || '');
                this.showResult();

                return;
            }

            this.setMessage(config.messages?.noWordsMarked || '');

            return;
        }

        this.endClock();
        this.play('game_over');
        this.handIn = {
            ...(transcript === '' ? {} : { transcript }),
            ...(requestId === '' ? {} : { speech_request_id: requestId }),
        };

        await this.submit();
    },

    async submit() {
        if (this.phase !== 'finished' || this.saving || this.playToken === '') {
            return;
        }

        const token = this.playToken;

        this.saving = true;
        this.failure = '';
        await this.clockEnd;

        const { ok, status, payload } = await sendInSession('POST', config.submitUrl, {
            play_token: token,
            marks: Object.values(this.marks),
            reader_name: this.readerName.trim(),
            ...this.handIn,
            ...(this.clockLost ? { clock_lost: true } : {}),
        });

        this.saving = false;

        if (! ok || typeof payload?.data?.wcpm !== 'number') {
            this.setMessage(status === 401
                ? (config.messages?.signInToSave || '')
                : (explanation(payload) || config.messages?.saveFailed || ''));

            // A dropped connection or a refused request never spent the run, so the
            // reading is handed in again rather than lost: only a spent or expired
            // run clears the token.
            const resendable = isResendable(status) && payload?.code !== SPENT_RUN_CODE;

            this.failure = resendable ? 'unsent' : 'lost';
            this.playToken = resendable ? token : '';
            this.showResult();

            return;
        }

        this.playToken = '';
        this.setMessage('');
        this.result = payload.data;
        this.showResult();
    },

    openReview() {
        if (! this.canCorrect || this.phase !== 'finished') {
            return;
        }

        this.resultOpen = false;
        this.savedMarks = { ...this.marks };
        this.chosenMarks = { ...this.marks };
        this.saveFailure = '';
        this.reviewState = 'correct';
        this.phase = 'review';
        this.setMessage(config.messages?.reviewOpened || '', 'info');
        this.$nextTick?.(() => this.page?.querySelector?.('.sread-review [aria-pressed="true"]')?.focus?.({ preventScroll: true }));
    },

    cancelReview() {
        if (this.phase !== 'review' || this.saving) {
            return;
        }

        this.marks = this.savedMarks;
        this.closeReview();
    },

    closeReview() {
        this.savedMarks = {};
        this.chosenMarks = {};
        this.saveFailure = '';
        this.phase = 'finished';
        this.setMessage('');
        this.showResult();
    },

    async saveReview() {
        if (this.phase !== 'review' || this.saving || this.markedCount === 0) {
            return;
        }

        this.saving = true;
        this.saveFailure = '';

        const { ok, payload } = await sendInSession('PATCH', `${config.submitUrl}/${this.result.probe_id}`, {
            marks: Object.values(this.marks),
        });

        this.saving = false;

        if (! ok || typeof payload?.data?.wcpm !== 'number') {
            this.saveFailure = explanation(payload) || config.messages?.correctionFailed || '';
            this.$nextTick?.(() => {
                if (! this.page?.contains(document.activeElement)) {
                    this.page?.querySelector('[data-sread-save]')?.focus({ preventScroll: true });
                }
            });

            return;
        }

        this.result = { ...this.result, ...payload.data };
        this.closeReview();
    },

    showResult() {
        this.resultOpen = true;
    },

    get resultShown() {
        return this.resultOpen && ! this.exitOpen;
    },

    get resultLines() {
        const scored = this.failure === '';

        return {
            failure: ! scored,
            unsaved: scored && this.result?.saved === false,
            limit: scored && this.result?.time_is_limit === true,
            heard: scored && this.readAloudRun,
        };
    },

    get resultNumbers() {
        const result = this.failure === '' ? this.result : null;
        const fact = (value) => (result ? value : null);

        return {
            tone: result?.words_read > 0 ? 'won' : 'finished',
            title: config.messages?.resultTitle || '',
            score: fact(result?.wcpm ?? 0),
            facts: {
                accuracy: fact(`${result?.accuracy ?? 0}%`),
                words: fact(`${result?.words_read ?? 0} / ${this.wordTotal}`),
                correct: fact(result?.correct_count ?? 0),
                errors: fact(result?.errors_count ?? 0),
                time: fact(`${clockLabel(result?.elapsed_seconds ?? 0)} / ${clockLabel(this.durationSeconds)}`),
                reader: result?.reader_name || null,
            },
        };
    },

    bindResult(root) {
        this.resultWindow = createResultWindow(root, { onClose: () => this.closeResult() });
    },

    syncResult(root) {
        const numbers = this.resultNumbers;
        const quiet = ! Object.values(this.resultLines).some(Boolean);

        if (! this.resultShown) {
            this.resultWindow?.close();

            return;
        }

        this.$nextTick(() => window.setTimeout(() => {
            if (this.resultShown) {
                root.querySelector('[data-result-detail]').hidden = quiet;
                this.resultWindow.open(numbers);
            }
        }, 0));
    },

    openResult() {
        if (this.result !== null || this.failure !== '') {
            this.showResult();
        }
    },

    closeResult() {
        this.resultOpen = false;
        this.$nextTick?.(() => window.setTimeout(() => {
            if (! this.prepareOpen && ! this.restartOpen) {
                this.page?.querySelector('[data-sread-result]')?.focus({ preventScroll: true });
            }
        }, 0));
    },

    restartFromResult() {
        this.closeResult();
        this.restart();
    },

    resendFromResult() {
        this.closeResult();
        this.submit();
    },

    restart() {
        if (this.unsent) {
            this.restartOpen = true;

            return;
        }

        this.releaseSpeechRun();
        this.resetRun();
        this.prepareOpen = true;
    },

    cancelRestart() {
        if (! this.restartOpen) {
            return;
        }

        this.restartOpen = false;
        this.openResult();
    },

    confirmRestart() {
        this.restartOpen = false;
        this.releaseSpeechRun();
        this.resetRun();
        this.prepareOpen = true;
    },

    requestExit() {
        this.exitOpen = true;
    },

    cancelExit() {
        this.exitOpen = false;
    },

    confirmExit() {
        this.stopTicker();
        this.stopCountdown();
        this.clearEnd();
        // The navigation starts before the answer arrives, so the request has to outlive
        // the document that sent it.
        this.releaseSpeechRun(true);
        this.abandonSpeech();
        window.location.assign(config.hubUrl);
    },

    destroy() {
        this.stopTicker();
        this.stopCountdown();
        this.clearEnd();
        this.releaseSpeechRun(true);
        this.abandonSpeech();

        if (this.fullscreenListener) {
            document.removeEventListener('fullscreenchange', this.fullscreenListener);
            this.fullscreenListener = null;
        }

        if (this.controlsObserver) {
            this.controlsObserver.disconnect();
            this.controlsObserver = null;
        }
    },
});

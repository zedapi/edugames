import '../css/speed-reading.css';
import {SPEAK_FAILED, createBoardSpeech} from './speech/board-speech.js';
import speechWorkletUrl from './speech/pcm-worklet.js?url';

const FONT_SCALES = [0.85, 1, 1.15, 1.35, 1.6];
const FONT_STORAGE_KEY = 'edugames:speed-reading:font-step';
const SOUND_STORAGE_KEY = 'edugames:speed-reading:sound';
const DEFAULT_FONT_STEP = 1;
// A transport failure, a validation refusal and a throttle all answer before the run
// is spent, so the reader can hand the same reading in again. The one 422 raised after
// the spend names itself, and that reading is over.
const RECOVERABLE_SUBMIT_STATUSES = [0, 422, 429];
const SPENT_RUN_CODE = 'reading_run_too_long';
const SCROLL_BAND = 0.6;
const SCROLL_EVERY_WORDS = 3;
const COUNTDOWN_FROM = 3;
const COUNTDOWN_STEP_MS = 800;
const GO_HOLD_MS = 500;

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const postJson = async (url, body, options) => {
    let response;

    try {
        response = await fetch(url, {
            ...(options || {}),
            method: 'POST',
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
    // ready → countdown → running → finished; the modal owns `ready`.
    phase: 'ready',
    prepareOpen: true,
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
        this.chooseDuration(this.durations[0]);
        this.fontStep = readStoredFontStep();
        this.soundOn = readStoredSound();
        this.fullscreenListener = () => {
            this.isFullscreen = Boolean(document.fullscreenElement);
        };
        document.addEventListener('fullscreenchange', this.fullscreenListener);
        this.publishControlsHeight();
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

    get holdsMarks() {
        return (this.phase === 'running' || this.phase === 'review') && this.markedCount > 0;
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
        const safe = Math.max(0, this.remaining);
        const minutes = Math.floor(safe / 60);
        const seconds = safe % 60;

        return `${minutes}:${String(seconds).padStart(2, '0')}`;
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
        if (this.phase === 'running' || this.phase === 'countdown') {
            return;
        }

        this.resetRun();
        this.prepareOpen = true;
    },

    cancelPrepare() {
        this.prepareOpen = false;
        this.abandonSpeech();
    },

    resetRun() {
        this.stopTicker();
        this.stopCountdown();
        this.abandonSpeech();
        this.phase = 'ready';
        this.cursor = 0;
        this.marks = {};
        this.result = null;
        this.resultOpen = false;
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
        if (this.phase === 'countdown' || this.phase === 'running') {
            return;
        }

        this.unlockSounds();

        if (this.readAloudChosen && this.readAloudAvailable) {
            // Before the clock, not after it: a permission prompt that opens while the
            // reading runs costs the child the seconds it is shown for, and a run stopped
            // during the prompt would have left the microphone open behind it.
            this.preparing = true;
            const acquired = await this.acquireSpeech();
            this.preparing = false;

            if (! acquired) {
                return;
            }
        }

        this.prepareOpen = false;
        this.runCountdown();
    },

    async acquireSpeech() {
        this.buildSpeech();
        this.refusal = '';

        return this.speech.acquire();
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
        if (this.starting || this.phase === 'running') {
            return;
        }

        this.starting = true;
        this.setMessage('');
        // The mode is declared before the clock, and the server stores it with the token:
        // the submit cannot restate it afterwards.
        const { ok, payload } = await postJson(config.startUrl, {
            marking_mode: this.readAloudChosen && this.readAloudAvailable ? 'read_aloud' : 'tap',
            duration: this.durationSeconds,
        });
        this.starting = false;

        if (! ok || ! payload?.data?.play_token) {
            this.phase = 'ready';
            this.prepareOpen = true;
            // The page notice sits under the dialog's dim, so the dialog states it too.
            const explained = Boolean(payload?.code || payload?.errors);
            this.setMessage((explained && payload.message) || config.messages?.startFailed || '');
            // The microphone was acquired in the confirm click: no reading follows this
            // answer, so nothing may keep it open behind the dialog.
            this.abandonSpeech();
            this.effectiveMode = 'tap';

            return;
        }

        this.playToken = payload.data.play_token;
        this.marks = {};
        this.cursor = 0;
        this.result = null;
        this.remaining = this.durationSeconds;
        this.deadline = Date.now() + this.durationSeconds * 1000;
        this.phase = 'running';
        this.ticker = window.setInterval(() => this.tick(), 250);

        if (this.readAloudChosen && this.readAloudAvailable) {
            await this.openSpeech();
        }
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
        const { ok, payload } = await postJson(config.speech?.token_url || '', {
            passage: config.speech?.passage || '',
            play_token: this.playToken,
            language: config.speech?.language || '',
        });

        if (! ok || typeof payload?.data?.token !== 'string') {
            throw Object.assign(new Error('mint'), { code: payload?.code || 'speech_unavailable' });
        }

        // From here the run holds the reader's one speech claim, whatever the socket,
        // the microphone or the submit do next.
        this.claimedRun = true;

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
                onMarks: (marks, misses, cursor) => this.applyHeard(marks, misses, cursor),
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
        const opened = await this.speech.open(() => this.mintSpeechToken());

        if (! opened) {
            this.effectiveMode = 'tap';

            if (this.refusal !== '') {
                this.setMessage(this.refusalMessage(this.refusal));
            }

            return false;
        }

        // The run may have stopped while the socket was opening: nothing listens for
        // what it would hear, so the capture it holds is released here.
        if (this.phase !== 'running') {
            this.abandonSpeech();
            this.effectiveMode = 'tap';

            return false;
        }

        return true;
    },

    speechRefused(code) {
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

        if (this.capturing || this.phase === 'running' || this.phase === 'review') {
            this.micOff = true;
        }

        this.capturing = false;
    },

    // The tone belongs to the message, not to whatever refusal the board was last left
    // in: a save failure reads as a failure, and the review announcement stays neutral.
    setMessage(message, tone = 'warning') {
        this.message = message;
        this.messageTone = tone;
    },

    refusalMessage(code) {
        const cause = config.messages?.[`refusal_${code}`] || config.messages?.speechStopped || '';

        if (code === SPEAK_FAILED || cause === '') {
            return cause;
        }

        // A reading stays read-aloud to its end, so a tap during the run speaks the word
        // and marks nothing: only the review that Stop opens takes the adult's marks.
        // Asked after the fallback has run: a refusal at run open leaves the reading in
        // tap mode with no Stop button, so only a still-live read-aloud run names Stop.
        const next = this.readAloudRun && this.phase === 'running'
            ? config.messages?.continueStop
            : config.messages?.continueTap;

        return next ? `${cause} ${next}` : cause;
    },

    applyHeard(marks, misses, cursor) {
        // Running only: in review the marks are the adult's, and a recognizer event
        // landing late would replace the corrections wholesale.
        if (! this.readAloudRun || this.phase !== 'running') {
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

        // The passage is the run's own end. Past its last word there is nothing left to
        // recognise, so the run stops itself and hands its marks to the adult's review
        // instead of holding the microphone open and the clock running on a child who
        // has finished reading.
        if (this.wordTotal > 0 && cursor >= this.wordTotal) {
            this.stopReading();
        }
    },

    followCursor() {
        const node = this.$el?.querySelector?.(`[data-sread-index="${this.cursor}"]`);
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

    stopReading() {
        if (this.phase !== 'running') {
            return;
        }

        this.stopTicker();

        if (! this.readAloudRun) {
            this.finish();

            return;
        }

        this.speech?.stop();
        this.capturing = false;
        this.phase = 'review';
        this.reviewState = 'correct';
        this.setMessage(config.messages?.reviewOpened || '', 'info');
        this.releaseSpeechRun();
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
    // as read. A read-aloud run writes no marks by tapping at all — the recognizer owns
    // them until Stop opens the adult's review.
    isMarkable(index) {
        if (this.phase === 'review') {
            return this.readAloudRun && index <= this.cursor;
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

    // The index-addressed correction never moves the cursor: advancing from a word the
    // reader left behind would submit the reading on the second tap.
    writeReviewMark(index) {
        if (this.reviewState === 'clear') {
            const { [index]: removed, ...rest } = this.marks;
            this.marks = rest;

            return;
        }

        this.marks = { ...this.marks, [index]: { index, state: this.reviewState } };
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

        this.focusCursor();
    },

    focusCursor() {
        const node = this.$el?.querySelector?.(`[data-sread-index="${this.cursor}"]`);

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
        if ((this.phase !== 'running' && this.phase !== 'review') || this.saving) {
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
            this.setMessage(config.messages?.noWordsMarked || '');

            return;
        }

        this.play('game_over');
        this.saving = true;

        const { ok, status, payload } = await postJson(config.submitUrl, {
            play_token: this.playToken,
            marks: Object.values(this.marks),
            reader_name: this.readerName.trim(),
            ...(transcript === '' ? {} : { transcript }),
            ...(requestId === '' ? {} : { speech_request_id: requestId }),
        });

        this.saving = false;

        if (! ok || typeof payload?.data?.wcpm !== 'number') {
            this.setMessage(status === 401
                ? (config.messages?.signInToSave || '')
                : (payload?.message || config.messages?.saveFailed || ''));

            // A dropped connection or a refused request never spent the run, so the
            // reading is handed in again rather than lost: only a spent or expired
            // run clears the token.
            if (RECOVERABLE_SUBMIT_STATUSES.includes(status) && payload?.code !== SPENT_RUN_CODE) {
                // Returning a read-aloud run to `running` would re-mint its token and
                // open the microphone while the adult is reading the error.
                this.phase = this.readAloudRun ? 'review' : 'running';

                return;
            }

            this.playToken = '';

            return;
        }

        this.playToken = '';

        this.result = payload.data;
        this.resultOpen = true;
    },

    openResult() {
        this.resultOpen = this.result !== null;
    },

    closeResult() {
        this.resultOpen = false;
    },

    restart() {
        if (this.reviewing && this.markedCount > 0) {
            this.restartOpen = true;

            return;
        }

        this.releaseSpeechRun();
        this.resetRun();
        this.prepareOpen = true;
    },

    cancelRestart() {
        this.restartOpen = false;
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
        // The navigation starts before the answer arrives, so the request has to outlive
        // the document that sent it.
        this.releaseSpeechRun(true);
        this.abandonSpeech();
        window.location.assign(config.hubUrl);
    },

    destroy() {
        this.stopTicker();
        this.stopCountdown();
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

import {DEFAULT_LIMITS, createMatcher as defaultMatcher} from './matcher.js';
import {startCapture as defaultCapture} from './capture.js';
import {createLiveSession as defaultSession} from './live-socket.js';

export const SPEAK_FAILED = 'speak_failed';

// The service answers two short syntheses at a time for the whole site, so the passage is
// warmed a word or two ahead of the tap rather than in one pass over every word.
export const PREFETCH_AHEAD = 2;

// A clip that never reports its end would otherwise hold the microphone shut for the rest
// of the reading.
export const SPEAK_GATE_MS = 6000;

export function limitsFrom(source) {
    const given = source || {};

    return {
        window: Number(given.window) > 0 ? Number(given.window) : DEFAULT_LIMITS.window,
        span: Number(given.span) > 0 ? Number(given.span) : DEFAULT_LIMITS.span,
        ratio: Number(given.ratio) > 0 ? Number(given.ratio) : DEFAULT_LIMITS.ratio,
        stemFloor: Number(given.stem_floor) > 0 ? Number(given.stem_floor) : DEFAULT_LIMITS.stemFloor,
        stems: true,
        reanchorAfter: Number(given.reanchor_after) > 0 ? Number(given.reanchor_after) : DEFAULT_LIMITS.reanchorAfter,
        anchor: Number(given.anchor) > 0 ? Number(given.anchor) : DEFAULT_LIMITS.anchor,
    };
}

export function createBoardSpeech({
    words = [],
    speech = {},
    handlers = {},
    createMatcher = defaultMatcher,
    createLiveSession = defaultSession,
    startCapture = defaultCapture,
    moduleUrl,
    audioFactory = (source) => new Audio(source),
    fetcher = (...args) => fetch(...args),
    revoke = (url) => URL.revokeObjectURL(url),
    objectUrl = (blob) => URL.createObjectURL(blob),
    timer = {set: (fn, ms) => setTimeout(fn, ms), clear: (id) => clearTimeout(id)},
}) {
    const language = String(speech.language || 'uz');
    const limits = limitsFrom(speech.matcher);
    const clips = new Map();
    let matcher = null;
    let live = null;
    let capture = null;
    let playing = null;
    let spoken = '';
    let token = '';
    let committed = '';
    let requestId = '';
    let abandoned = 0;
    let settledText = '';
    let openText = '';
    let ready = false;
    let speaking = false;
    let hearing = false;
    let muted = false;
    let gate = 0;
    let warming = false;

    const announce = (name, ...payload) => {
        if (typeof handlers[name] === 'function') {
            handlers[name](...payload);
        }
    };

    const sorted = (set) => {
        const out = [];
        set.forEach((index) => out.push(index));

        return out.sort((left, right) => left - right);
    };

    const publish = (state, confirmed) => {
        announce('onMarks', sorted(state.greened), sorted(state.missed), state.cursor, {
            confirmed,
            heard: `${settledText} ${openText}`.trim(),
        });
    };

    // A pause counts as the reader's own silence only while the reader could be heard: not
    // while a word is being played to them, nor while the socket is being opened again.
    const tellHearing = () => {
        const next = ready && !speaking;

        if (next !== hearing) {
            hearing = next;
            announce('onHearing', hearing);
        }
    };

    const openMicrophone = () => {
        if (gate) {
            timer.clear(gate);
            gate = 0;
        }
        muted = false;
        speaking = false;
        tellHearing();
    };

    const stopAudio = () => {
        if (playing) {
            playing.pause?.();
            playing = null;
        }
        openMicrophone();
        spoken = '';
        announce('onSpeaking', '');
    };

    const dropClips = () => {
        clips.forEach((url) => revoke(url));
        clips.clear();
    };

    const clipFor = async (word) => {
        const held = clips.get(word);

        if (held) {
            return held;
        }

        const response = await fetcher(String(speech.speak_path || ''), {
            method: 'POST',
            headers: {
                Authorization: `Bearer ${token}`,
                'Content-Type': 'application/json',
                Accept: 'audio/mpeg',
            },
            credentials: 'omit',
            body: JSON.stringify({text: word, voice: String(speech.voice || '')}),
        });

        if (!response || !response.ok) {
            throw new Error(SPEAK_FAILED);
        }

        const url = objectUrl(await response.blob());
        clips.set(word, url);

        return url;
    };

    const releaseCapture = () => {
        if (capture) {
            capture.stop();
            capture = null;
        }
        announce('onCapture', false);
    };

    return {
        get capturing() {
            return capture !== null;
        },

        // What the recognizer committed, and the id of the recording it committed from.
        // Read at submit; a reading that never opened a socket reports neither.
        get transcript() {
            return committed;
        },

        get requestId() {
            return requestId;
        },

        get speaking() {
            return spoken;
        },

        get live() {
            return live !== null && !live.stopped;
        },

        get token() {
            return token;
        },

        async acquire() {
            if (capture !== null) {
                return true;
            }

            const asked = abandoned;
            let opened;
            try {
                opened = await startCapture({
                    frameMs: 100,
                    policyAllowed: speech.microphone_allowed !== false,
                    moduleUrl,
                    onFrame: (frame) => {
                        if (muted) {
                            return;
                        }

                        if (live) {
                            live.send(frame);
                        }
                    },
                });
            } catch (error) {
                if (asked === abandoned) {
                    announce('onRefused', (error && error.code) || 'mic_absent');
                }

                return false;
            }

            // The browser's question was answered after the dialog had been closed.
            if (asked !== abandoned) {
                opened.stop();

                return false;
            }

            capture = opened;
            announce('onCapture', true);

            return true;
        },

        async open(mint) {
            matcher = createMatcher({words, limits, language});
            committed = '';
            requestId = '';
            settledText = '';
            openText = '';
            const session = createLiveSession({
                url: String(speech.socket_url || ''),
                language,
                mint: async () => {
                    token = String((await mint()) || '');

                    return token;
                },
                attempts: 2,
                handlers: {
                    onReady: (body) => {
                        requestId = typeof body?.request_id === 'string' ? body.request_id : '';
                        ready = true;
                        tellHearing();
                        announce('onReady');
                    },
                    onPartial: (text) => {
                        openText = text;
                        publish(matcher.partial(text), false);
                    },
                    onCommit: (text) => {
                        committed = committed === '' ? text : `${committed} ${text}`;
                        settledText = `${settledText} ${text}`.trim();
                        openText = '';
                        publish(matcher.commit(text), true);
                    },
                    onReplace: (text) => {
                        settledText = text;
                        openText = '';
                        publish(matcher.replace(text), true);
                    },
                    onFinal: () => announce('onFinal'),
                    onDropped: () => {
                        matcher.seal();
                        ready = false;
                        tellHearing();
                    },
                    onRefused: (code) => {
                        ready = false;
                        tellHearing();
                        releaseCapture();
                        announce('onRefused', code);
                    },
                },
            });

            live = session;
            const started = await session.start();

            // An abandoned reading must not reach the microphone again below.
            if (live !== session) {
                return false;
            }

            if (!started) {
                live = null;

                return false;
            }

            // The microphone is acquired in the confirm click, before the clock, so that a
            // permission prompt cannot run while the reading does. A run that opens without
            // one is a run whose capture was released meanwhile.
            if (capture === null && !(await this.acquire())) {
                live.stop();
                live = null;

                return false;
            }

            return true;
        },

        // Answers whether a last result is still on its way.
        stop() {
            const expecting = live !== null && ready;

            releaseCapture();
            stopAudio();
            if (live) {
                live.end();
            }

            return expecting;
        },

        abandon() {
            abandoned += 1;
            releaseCapture();
            stopAudio();
            dropClips();
            if (live) {
                live.stop();
                live = null;
            }
            ready = false;
            tellHearing();
            matcher = null;
            token = '';
        },

        get muted() {
            return muted;
        },

        get warmed() {
            return clips.size;
        },

        async speak(word) {
            if (String(speech.speak_path || '') === '' || !token) {
                announce('onRefused', SPEAK_FAILED);

                return false;
            }
            stopAudio();
            spoken = word;
            speaking = true;
            tellHearing();
            announce('onSpeaking', word);

            let url;
            try {
                url = await clipFor(word);
            } catch (error) {
                stopAudio();
                announce('onRefused', SPEAK_FAILED);

                return false;
            }

            // A second tap while this clip was fetched owns the cue now, and playing this
            // one over it would speak a word the board no longer points at.
            if (spoken !== word) {
                return false;
            }

            try {
                playing = audioFactory(url);
                playing.onended = () => stopAudio();
                // The recognizer must not hear the clip and green the word the child only
                // listened to; the gate reopens the microphone even if the clip never ends.
                muted = true;
                gate = timer.set(openMicrophone, SPEAK_GATE_MS);
                await playing.play();
            } catch (error) {
                stopAudio();
                announce('onRefused', SPEAK_FAILED);

                return false;
            }

            return true;
        },

        /**
         * Warms the words just past the one that was tapped, one request at a time: the
         * next tap then plays from the cache instead of waiting on the service.
         */
        async warm(from, ahead = PREFETCH_AHEAD) {
            if (warming || String(speech.speak_path || '') === '' || !token) {
                return 0;
            }

            warming = true;
            let warmedNow = 0;

            try {
                for (let index = from; index < Math.min(words.length, from + ahead); index += 1) {
                    const word = words[index];

                    if (typeof word !== 'string' || word === '' || clips.has(word)) {
                        continue;
                    }

                    try {
                        await clipFor(word);
                        warmedNow += 1;
                    } catch (error) {
                        break;
                    }
                }
            } finally {
                warming = false;
            }

            return warmedNow;
        },
    };
}

import {DEFAULT_LIMITS, createMatcher as defaultMatcher} from './matcher.js';
import {startCapture as defaultCapture} from './capture.js';
import {createLiveSession as defaultSession} from './live-socket.js';

export const SPEAK_FAILED = 'speak_failed';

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
}) {
    const language = String(speech.language || 'uz');
    const limits = limitsFrom(speech.matcher);
    let matcher = null;
    let live = null;
    let capture = null;
    let playing = null;
    let playingUrl = '';
    let spoken = '';
    let token = '';
    let committed = '';
    let requestId = '';

    const announce = (name, ...payload) => {
        if (typeof handlers[name] === 'function') {
            handlers[name](...payload);
        }
    };

    const publish = (state) => {
        const marks = [];
        state.greened.forEach((index) => marks.push(index));
        marks.sort((left, right) => left - right);
        announce('onMarks', marks, state.cursor);
    };

    const stopAudio = () => {
        if (playing) {
            playing.pause?.();
            playing = null;
        }
        if (playingUrl) {
            revoke(playingUrl);
            playingUrl = '';
        }
        spoken = '';
        announce('onSpeaking', '');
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

            try {
                capture = await startCapture({
                    frameMs: 100,
                    policyAllowed: speech.microphone_allowed !== false,
                    moduleUrl,
                    onFrame: (frame) => live && live.send(frame),
                });
            } catch (error) {
                announce('onRefused', (error && error.code) || 'mic_absent');

                return false;
            }

            announce('onCapture', true);

            return true;
        },

        async open(mint) {
            matcher = createMatcher({words, limits, language});
            committed = '';
            requestId = '';
            live = createLiveSession({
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
                    },
                    onPartial: (text) => publish(matcher.partial(text)),
                    onCommit: (text) => {
                        committed = committed === '' ? text : `${committed} ${text}`;
                        publish(matcher.commit(text));
                    },
                    onReplace: (text) => publish(matcher.replace(text)),
                    onDropped: () => matcher.seal(),
                    onRefused: (code) => {
                        releaseCapture();
                        announce('onRefused', code);
                    },
                },
            });

            if (!(await live.start())) {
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

        stop() {
            releaseCapture();
            stopAudio();
            if (live) {
                live.end();
            }
        },

        abandon() {
            releaseCapture();
            stopAudio();
            if (live) {
                live.stop();
                live = null;
            }
            matcher = null;
            token = '';
        },

        async speak(word) {
            const path = String(speech.speak_path || '');
            if (path === '' || !token) {
                announce('onRefused', SPEAK_FAILED);

                return false;
            }
            stopAudio();
            spoken = word;
            announce('onSpeaking', word);
            let response;
            try {
                response = await fetcher(path, {
                    method: 'POST',
                    headers: {
                        Authorization: `Bearer ${token}`,
                        'Content-Type': 'application/json',
                        Accept: 'audio/mpeg',
                    },
                    credentials: 'omit',
                    body: JSON.stringify({text: word, voice: String(speech.voice || '')}),
                });
            } catch (error) {
                stopAudio();
                announce('onRefused', SPEAK_FAILED);

                return false;
            }
            if (!response || !response.ok) {
                stopAudio();
                announce('onRefused', SPEAK_FAILED);

                return false;
            }
            try {
                const blob = await response.blob();
                playingUrl = objectUrl(blob);
                playing = audioFactory(playingUrl);
                playing.onended = () => stopAudio();
                await playing.play();
            } catch (error) {
                stopAudio();
                announce('onRefused', SPEAK_FAILED);

                return false;
            }

            return true;
        },
    };
}

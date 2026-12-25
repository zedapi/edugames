export const SOCKET_LOST = 'socket_lost';
export const TOKEN_FAILED = 'token_failed';

export function wordsText(words) {
    if (!Array.isArray(words)) {
        return '';
    }
    let out = '';
    words.forEach((word, index) => {
        if (!word || typeof word.text !== 'string') {
            return;
        }
        if (index && !word.join) {
            out += ' ';
        }
        out += word.text;
    });

    return out;
}

export function createLiveSession({
    url,
    language,
    script = 'latin',
    apostrophe = 'ascii',
    mint,
    attempts = 2,
    socketFactory = (target) => new WebSocket(target),
    handlers = {},
}) {
    let socket = null;
    let ready = false;
    let closing = false;
    let stopped = false;
    let left = attempts;
    const pending = [];

    const announce = (name, payload) => {
        if (typeof handlers[name] === 'function') {
            handlers[name](payload);
        }
    };

    const refuse = (code) => {
        stopped = true;
        ready = false;
        announce('onRefused', code);
    };

    const teardown = () => {
        if (!socket) {
            return;
        }
        const live = socket;
        socket = null;
        ready = false;
        live.onopen = null;
        live.onmessage = null;
        live.onerror = null;
        live.onclose = null;
        if (live.readyState === 0 || live.readyState === 1) {
            live.close();
        }
    };

    const receive = (event) => {
        if (typeof event.data !== 'string') {
            return;
        }
        let body;
        try {
            body = JSON.parse(event.data);
        } catch (error) {
            return;
        }
        if (!body || typeof body.type !== 'string') {
            return;
        }
        if (body.type === 'ready') {
            ready = true;
            while (pending.length) {
                socket.send(pending.shift());
            }
            announce('onReady', body);

            return;
        }
        if (body.type === 'partial') {
            announce('onPartial', wordsText([...(body.open || []), ...(body.tail || [])]));

            return;
        }
        if (body.type === 'commit') {
            announce('onCommit', wordsText(body.words));

            return;
        }
        if (body.type === 'replace') {
            announce('onReplace', wordsText(body.words));

            return;
        }
        if (body.type === 'final') {
            closing = true;
            announce('onFinal', body);
            teardown();

            return;
        }
        if (body.type === 'error') {
            left = 0;
            refuse(typeof body.code === 'string' ? body.code.toLowerCase() : SOCKET_LOST);
            teardown();
        }
    };

    const dropped = () => {
        if (closing || stopped) {
            return;
        }
        teardown();
        left -= 1;
        if (left <= 0) {
            refuse(SOCKET_LOST);

            return;
        }
        announce('onDropped');
        open().catch(() => refuse(SOCKET_LOST));
    };

    async function open() {
        if (stopped) {
            return false;
        }
        let token;
        try {
            token = await mint();
        } catch (error) {
            if (stopped) {
                return false;
            }
            left = 0;
            refuse(error && typeof error.code === 'string' ? error.code : TOKEN_FAILED);

            return false;
        }
        // The reading may have given up while the token was on its way: a socket opened now
        // would hold a session nobody listens to.
        if (stopped) {
            return false;
        }
        if (!token) {
            left = 0;
            refuse(TOKEN_FAILED);

            return false;
        }
        try {
            socket = socketFactory(url);
            socket.binaryType = 'arraybuffer';
            socket.onopen = () => socket && socket.send(JSON.stringify({token, language, script, apostrophe}));
            socket.onmessage = receive;
            socket.onerror = () => {};
            socket.onclose = dropped;
        } catch (error) {
            socket = null;
            left = 0;
            refuse(SOCKET_LOST);

            return false;
        }

        return true;
    }

    return {
        get ready() {
            return ready;
        },
        get stopped() {
            return stopped;
        },
        start() {
            closing = false;
            stopped = false;
            left = attempts;

            return open();
        },
        send(frame) {
            if (stopped || closing || !socket) {
                return;
            }
            if (!ready) {
                if (pending.length < 50) {
                    pending.push(frame);
                }

                return;
            }
            socket.send(frame);
        },
        end() {
            if (!socket || stopped) {
                closing = true;
                teardown();

                return;
            }
            closing = true;
            if (ready) {
                socket.send(JSON.stringify({type: 'end'}));

                return;
            }
            teardown();
        },
        stop() {
            stopped = true;
            closing = true;
            pending.length = 0;
            teardown();
        },
    };
}

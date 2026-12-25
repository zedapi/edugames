import {io} from 'socket.io-client';
import {postJson} from './dom.js';
import {backoff} from './online-logic.js';

const REFRESH_SHARE = 0.6;
const REFRESH_RETRY_MS = 10000;
const UNAVAILABLE_AFTER_MS = 20000;
const ACK_TIMEOUT_MS = 8000;
const UNAUTHORIZED_LIMIT = 3;
const REFUSED_BASE_MS = 2500;
const REFUSED_MAX_MS = 60000;

let shared = null;

export function getConnection(boot) {
    if (!shared) {
        shared = createConnection(boot);
    }
    return shared;
}

function createConnection(boot) {
    const listeners = new Map();
    const statusListeners = new Set();
    let socket = null;
    let status = 'connecting';
    let lostAt = 0;
    let refreshTimer = null;
    let unavailableTimer = null;
    let reconnectTimer = null;
    let unauthorizedCount = 0;
    let refusedCount = 0;
    let closed = false;
    let expiresIn = 300;

    function setStatus(next) {
        if (status === next) {
            return;
        }
        status = next;
        statusListeners.forEach((listener) => listener(status));
    }

    async function mintToken() {
        let response;
        try {
            response = await postJson(boot.urls.token, {});
        } catch (error) {
            return {token: null, authFailed: false};
        }
        if (response.status === 401 || response.status === 403 || response.status === 419) {
            return {token: null, authFailed: true};
        }
        if (!response.ok) {
            return {token: null, authFailed: false};
        }
        try {
            const body = await response.json();
            if (body && body.ok && body.token) {
                expiresIn = Number(body.expires_in) || 300;
                return {token: String(body.token), authFailed: false};
            }
        } catch (error) {
            return {token: null, authFailed: false};
        }
        return {token: null, authFailed: false};
    }

    function expire() {
        closed = true;
        clearTimeout(refreshTimer);
        clearTimeout(unavailableTimer);
        clearTimeout(reconnectTimer);
        if (socket) {
            socket.disconnect();
        }
        setStatus('expired');
    }

    function scheduleRefresh(delay) {
        clearTimeout(refreshTimer);
        refreshTimer = setTimeout(refreshNow, delay);
    }

    async function refreshNow() {
        if (closed) {
            return {ok: false, code: 'unauthorized'};
        }
        const minted = await mintToken();
        if (minted.authFailed) {
            expire();
            return {ok: false, code: 'unauthorized'};
        }
        if (!minted.token) {
            scheduleRefresh(REFRESH_RETRY_MS);
            return {ok: false, code: 'unavailable'};
        }
        const answer = await emit('session:refresh', {token: minted.token});
        if (answer.ok) {
            scheduleRefresh(Math.max(5000, expiresIn * 1000 * REFRESH_SHARE));
        } else {
            scheduleRefresh(REFRESH_RETRY_MS);
        }
        return answer;
    }

    function markLost() {
        if (status !== 'expired') {
            setStatus(status === 'unavailable' ? 'unavailable' : 'reconnecting');
        }
        if (lostAt) {
            return;
        }
        lostAt = performance.now();
        clearTimeout(unavailableTimer);
        unavailableTimer = setTimeout(() => {
            if (status === 'reconnecting') {
                setStatus('unavailable');
            }
        }, UNAVAILABLE_AFTER_MS);
    }

    function retryLater(delay = backoff(unauthorizedCount)) {
        clearTimeout(reconnectTimer);
        if (closed) {
            return;
        }
        reconnectTimer = setTimeout(() => {
            if (!closed && socket && !socket.connected) {
                socket.connect();
            }
        }, delay);
    }

    function dispatch(event, args) {
        (listeners.get(event) || []).slice().forEach((listener) => listener(...args));
    }

    function connect() {
        socket = io(boot.socket.url || undefined, {
            path: boot.socket.path,
            transports: ['websocket', 'polling'],
            reconnection: true,
            reconnectionDelay: 500,
            reconnectionDelayMax: 5000,
            timeout: 8000,
            auth: (callback) => {
                mintToken().then((minted) => {
                    if (minted.authFailed) {
                        expire();
                        callback({token: ''});
                        return;
                    }
                    callback({token: minted.token || ''});
                });
            },
        });

        socket.on('connect', () => {
            lostAt = 0;
            unauthorizedCount = 0;
            refusedCount = 0;
            clearTimeout(unavailableTimer);
            setStatus('connected');
            scheduleRefresh(Math.max(5000, expiresIn * 1000 * REFRESH_SHARE));
        });

        socket.on('disconnect', (reason) => {
            if (closed) {
                return;
            }
            markLost();
            if (reason === 'io server disconnect') {
                retryLater();
            }
        });

        socket.on('connect_error', (error) => {
            if (closed) {
                return;
            }
            markLost();
            if (error && error.message === 'unauthorized') {
                unauthorizedCount += 1;
                if (unauthorizedCount >= UNAUTHORIZED_LIMIT) {
                    expire();
                    return;
                }
                retryLater();
            } else if (!socket.active) {
                refusedCount += 1;
                retryLater(backoff(refusedCount, REFUSED_BASE_MS, REFUSED_MAX_MS));
            }
        });

        socket.on('session:expired', () => {
            if (!closed) {
                markLost();
                socket.disconnect();
                retryLater();
            }
        });

        socket.onAny((event, ...args) => dispatch(event, args));
    }

    function emit(event, payload, timeoutMs = ACK_TIMEOUT_MS) {
        return new Promise((resolve) => {
            if (!socket || !socket.connected) {
                resolve({ok: false, code: 'offline'});
                return;
            }
            let done = false;
            const timer = setTimeout(() => {
                if (!done) {
                    done = true;
                    resolve({ok: false, code: 'timeout'});
                }
            }, timeoutMs);
            socket.emit(event, payload || {}, (answer) => {
                if (done) {
                    return;
                }
                done = true;
                clearTimeout(timer);
                if (answer && answer.ok) {
                    resolve({ok: true, data: answer.data || {}});
                } else {
                    resolve({ok: false, code: answer && answer.code ? answer.code : 'unavailable'});
                }
            });
        });
    }

    function on(event, listener) {
        const list = listeners.get(event) || [];
        list.push(listener);
        listeners.set(event, list);
        return () => {
            listeners.set(event, (listeners.get(event) || []).filter((entry) => entry !== listener));
        };
    }

    function onStatus(listener) {
        statusListeners.add(listener);
        listener(status);
        return () => statusListeners.delete(listener);
    }

    function retryNow() {
        if (closed || !socket) {
            return;
        }
        unauthorizedCount = 0;
        clearTimeout(reconnectTimer);
        if (!socket.connected) {
            socket.connect();
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            retryNow();
        }
    });
    window.addEventListener('online', retryNow);

    connect();

    return {
        emit,
        on,
        onStatus,
        refreshNow,
        retryNow,
        getStatus: () => status,
        isConnected: () => Boolean(socket && socket.connected),
        close() {
            closed = true;
            clearTimeout(refreshTimer);
            clearTimeout(unavailableTimer);
            clearTimeout(reconnectTimer);
            if (socket) {
                socket.disconnect();
            }
        },
    };
}

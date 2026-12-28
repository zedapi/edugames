// Canonical storage for the free-games player name — one key for every game.
const KEY = 'edugames:free-games:player-name';

export function readSharedPlayerName() {
    try {
        return String(window.localStorage.getItem(KEY) || '').trim();
    } catch (e) {
        return '';
    }
}

export function persistSharedPlayerName(name) {
    const next = String(name || '').trim();

    try {
        if (next) {
            window.localStorage.setItem(KEY, next);
        } else {
            window.localStorage.removeItem(KEY);
        }
    } catch (e) {
        // localStorage can be unavailable in private/restricted modes.
    }
}

const LT = 60;
const GT = 62;
const DQ = 34;
const SQ = 39;
const BACKSLASH = 92;

function isAsciiSpace(byte) {
    return byte === 32 || (byte >= 9 && byte <= 13);
}

function lower(byte) {
    return byte >= 65 && byte <= 90 ? byte + 32 : byte;
}

function endsWith(bytes, index, word) {
    if (index <= word.length) return false;

    for (let offset = 1; offset <= word.length; offset += 1) {
        if (lower(bytes[index - offset]) !== word.charCodeAt(word.length - offset)) return false;
    }

    return true;
}

function stripTags(value) {
    const bytes = new TextEncoder().encode(value);
    const out = [];
    let state = 0;
    let depth = 0;
    let inQuote = 0;
    let last = 0;
    let brackets = 0;
    let isXml = false;

    for (let index = 0; index < bytes.length; index += 1) {
        const byte = bytes[index];
        const next = bytes[index + 1] ?? 0;
        const previous = index > 0 ? bytes[index - 1] : -1;

        if (byte === 0) continue;

        if (state === 0) {
            if (byte === LT) {
                if (inQuote) continue;
                if (isAsciiSpace(next)) {
                    out.push(byte);
                    continue;
                }
                last = LT;
                state = 1;
            } else if (byte === GT) {
                if (depth) {
                    depth -= 1;
                } else if (!inQuote) {
                    out.push(byte);
                }
            } else {
                out.push(byte);
            }
        } else if (state === 1) {
            if (byte === LT) {
                if (!inQuote && !isAsciiSpace(next)) depth += 1;
            } else if (byte === GT) {
                if (depth) {
                    depth -= 1;
                } else if (!inQuote) {
                    last = GT;
                    if (!(isXml && previous === 45)) {
                        inQuote = 0;
                        state = 0;
                        isXml = false;
                    }
                }
            } else if (byte === DQ || byte === SQ) {
                if (index !== 0 && (!inQuote || byte === inQuote)) inQuote = inQuote ? 0 : byte;
            } else if (byte === 33 && previous === LT) {
                state = 3;
                last = byte;
            } else if (byte === 63 && previous === LT) {
                brackets = 0;
                state = 2;
            }
        } else if (state === 2) {
            if (byte === 40) {
                if (last !== DQ && last !== SQ) {
                    last = 40;
                    brackets += 1;
                }
            } else if (byte === 41) {
                if (last !== DQ && last !== SQ) {
                    last = 41;
                    brackets -= 1;
                }
            } else if (byte === GT) {
                if (depth) {
                    depth -= 1;
                } else if (!inQuote && !brackets && last !== DQ && previous === 63) {
                    inQuote = 0;
                    state = 0;
                }
            } else if (byte === DQ || byte === SQ) {
                if (index >= 1 && previous !== BACKSLASH) {
                    if (last === byte) last = 0;
                    else if (last !== BACKSLASH) last = byte;
                    if (index !== 0 && (!inQuote || byte === inQuote)) inQuote = inQuote ? 0 : byte;
                }
            } else if ((byte === 108 || byte === 76) && index > 4 && endsWith(bytes, index, '?xm') && bytes[index - 4] === LT) {
                state = 1;
                isXml = true;
            }
        } else if (state === 3) {
            if (byte === GT) {
                if (depth) {
                    depth -= 1;
                } else if (!inQuote) {
                    inQuote = 0;
                    state = 0;
                }
            } else if (byte === DQ || byte === SQ) {
                if (index !== 0 && previous !== BACKSLASH && (!inQuote || byte === inQuote)) inQuote = inQuote ? 0 : byte;
            } else if (byte === 45 && index >= 2 && previous === 45 && bytes[index - 2] === 33) {
                state = 4;
            } else if ((byte === 101 || byte === 69) && index > 6 && endsWith(bytes, index, 'doctyp')) {
                state = 1;
            }
        } else if (byte === GT && !inQuote && index >= 2 && previous === 45 && bytes[index - 2] === 45) {
            inQuote = 0;
            state = 0;
        }
    }

    return new TextDecoder().decode(new Uint8Array(out));
}

const PHP_TRIM_START = /^[ \t\n\r\0\x0B]+/;
const PHP_TRIM_END = /[ \t\n\r\0\x0B]+$/;
const PCRE_UNICODE_SPACE = /[\t\n\v\f\r \u0085\u00a0\u1680\u180e\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+/gu;

function phpTrim(value) {
    return value.replace(PHP_TRIM_START, '').replace(PHP_TRIM_END, '');
}

export function normalizePlayerName(name) {
    const value = phpTrim(stripTags(phpTrim(String(name || ''))))
        .replace(PCRE_UNICODE_SPACE, ' ')
        .replace(/[^\p{L}\p{N} ._-]+/gu, '')
        .replace(/[\u115F\u1160\u3164\uFFA0]+/gu, '');

    return Array.from(phpTrim(value)).slice(0, 64).join('');
}

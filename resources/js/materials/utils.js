export function toast(type, message, options = {}) {
    window.dispatchEvent(new CustomEvent('toast', { detail: { type, message, ...options } }));
}

export function outcomeNotice(message, label, url) {
    const text = String(message || '');
    const name = String(label || '').trim();
    const href = String(url || '').trim();

    if (text === '') {
        return null;
    }

    if (name === '' || !href.startsWith('/') || href.startsWith('//')) {
        return { message: text, before: text, label: '', url: '', after: '' };
    }

    // The link rides along only when the copy names the section (retro-39): a sentence that
    // does not name it gets no link appended to its end.
    const index = text.indexOf(name);

    return index === -1
        ? { message: text, before: text, label: '', url: '', after: '' }
        : { message: text, before: text.slice(0, index), label: name, url: href, after: text.slice(index + name.length) };
}

export function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

export function jsonHeaders() {
    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrf(),
        'X-Requested-With': 'XMLHttpRequest',
        'X-Locale': document.documentElement.lang || '',
    };
}

export async function jsonFetch(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            ...(options.headers || {}),
        },
    });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
        const error = new Error(payload.message || 'Request failed');
        error.status = response.status;

        throw error;
    }

    return payload;
}

export function normalizeText(value) {
    const text = String(value || '')
        .replace(/[\u2018\u2019\u201B\u2032\u02BB\u02BC\u02B9\uFF07\u00B4\u0060]/g, "'")
        .replace(/[\u201C\u201D]/g, '"')
        .replace(/\u00A0/g, ' ');

    return typeof text.normalize === 'function' ? text.normalize('NFC') : text;
}

export function safeFilename(value, fallback = 'material') {
    return String(value || fallback)
        .trim()
        .replace(/[^\p{L}\p{N}_-]+/gu, '_')
        .replace(/_+/g, '_')
        .replace(/^_+|_+$/g, '') || fallback;
}

export function splitWordTokens(value, { digraphs = true } = {}) {
    const chars = Array.from(normalizeText(value).trim().replace(/\s+/g, '').replace(/[\-\u2010-\u2014\u2212\u00AD]/g, '').toUpperCase());
    const tokens = [];
    chars.forEach((char, index) => {
        if (char === "'") {
            if (tokens.length) tokens[tokens.length - 1] += "'";
            return;
        }

        if (digraphs && (char === 'C' || char === 'S') && chars[index + 1] === 'H') {
            tokens.push(`${char}H`);
            chars[index + 1] = '';
            return;
        }

        if (char) {
            tokens.push(char);
        }
    });

    return tokens;
}

export function crosswordWordTokens(word) {
    const tokens = splitWordTokens(word?.word);
    const length = Number(word?.length);

    if (!Number.isInteger(length) || length < 1 || length === tokens.length) {
        return tokens;
    }

    const letters = splitWordTokens(word?.word, { digraphs: false });

    return letters.length === length ? letters : tokens;
}

export function crosswordWordCells(word, startY = Number(word?.y || 0)) {
    const down = word?.direction === 'down';
    const x = Number(word?.x || 0);

    return crosswordWordTokens(word).map((letter, index) => ({
        col: down ? x : x + index,
        row: down ? startY + index : startY,
        letter,
    }));
}

export function downStartFitsCrossings(words, target, startY) {
    const occupied = new Map();

    words.forEach((word) => {
        if (word === target) {
            return;
        }

        crosswordWordCells(word).forEach((cell) => occupied.set(`${cell.row}:${cell.col}`, cell.letter));
    });

    return crosswordWordCells(target, startY).every((cell) => {
        const letter = occupied.get(`${cell.row}:${cell.col}`);

        return letter === undefined || letter === cell.letter;
    });
}

export function cleanPdfText(value, fallback = '') {
    const text = normalizeText(value)
        .replace(/\s+/g, ' ')
        .trim();

    return text || fallback;
}

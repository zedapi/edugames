import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it } from 'node:test';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..');

// Every game bundle keeps its own escapeHtml because they are separate IIFEs, so the
// guard has to cover each definition rather than one shared import.
const SOURCES = [
    'resources/jeopardy/builder.js',
    'resources/jeopardy/script.js',
    'resources/online-quiz/script.js',
    'resources/tug-of-war/audio-panel.js',
];

function extractEscapeHtml(relativePath) {
    const source = readFileSync(resolve(ROOT, relativePath), 'utf8');
    const start = source.indexOf('function escapeHtml');

    assert.notEqual(start, -1, `${relativePath} defines no escapeHtml`);

    const signature = source.slice(start, source.indexOf(')', start) + 1);
    const parameter = signature.slice(signature.indexOf('(') + 1, -1).trim() || 'value';

    let depth = 0;
    let index = source.indexOf('{', start);
    const bodyStart = index;

    for (; index < source.length; index++) {
        if (source[index] === '{') depth++;
        if (source[index] === '}') {
            depth--;
            if (depth === 0) break;
        }
    }

    const body = source.slice(bodyStart + 1, index);

    // eslint-disable-next-line no-new-func
    return new Function(parameter, body);
}

describe('escapeHtml', () => {
    for (const relativePath of SOURCES) {
        it(`escapes attribute-breaking characters in ${relativePath}`, () => {
            const escapeHtml = extractEscapeHtml(relativePath);

            // A text-node based implementation passes the first three and fails these two,
            // which is exactly how a nickname escaped an attribute it was pasted into.
            assert.equal(escapeHtml('a"b').includes('"'), false);
            assert.equal(escapeHtml("a'b").includes("'"), false);

            assert.equal(escapeHtml('<b>').includes('<'), false);
            assert.equal(escapeHtml('<b>').includes('>'), false);
            assert.equal(escapeHtml('a&b'), 'a&amp;b');

            assert.equal(escapeHtml('plain text'), 'plain text');
            assert.equal(escapeHtml(''), '');
        });
    }
});

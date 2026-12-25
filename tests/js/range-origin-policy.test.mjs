import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it } from 'node:test';

import { policy } from '../browser/support/range-origin.mjs';

// The directory holding the two committed conf files, overridable so the red
// proof for this test runs on a scratch copy instead of mutating a deploy file
// in a shared tree (2026-09-10-qa.md QA-02).
const CONF_ROOT = process.env.RANGE_ORIGIN_CONF_ROOT
    ? resolve(process.env.RANGE_ORIGIN_CONF_ROOT)
    : resolve(dirname(fileURLToPath(import.meta.url)), '../../deploy/nginx');

// The measurement origin mirrors the committed nginx policy by hand-copied
// constants, so an edit to either file would silently move every byte the
// tug-of-war budget spec counts (2026-09-09-qa-02.md QA-03).
const GZIP_CONF = readFileSync(resolve(CONF_ROOT, 'gzip.conf'), 'utf8');
const CACHE_CONF = readFileSync(resolve(CONF_ROOT, 'cache.conf'), 'utf8');

function directive(conf, name) {
    const match = new RegExp(`^\\s*${name}\\s+([^;]+);`, 'm').exec(conf);

    assert.notEqual(match, null, `gzip.conf declares no ${name}`);

    return match[1].trim();
}

function gzipTypes() {
    const match = /gzip_types([^;]+);/.exec(GZIP_CONF);

    assert.notEqual(match, null, 'gzip.conf declares no gzip_types');

    return match[1].split(/\s+/).map((value) => value.trim()).filter(Boolean);
}

function cacheControlOf(prefix) {
    const start = CACHE_CONF.indexOf(`location ^~ ${prefix} {`);

    assert.notEqual(start, -1, `cache.conf has no location block for ${prefix}`);

    const block = CACHE_CONF.slice(start, CACHE_CONF.indexOf('\n}', start));
    const match = /add_header\s+Cache-Control\s+"([^"]+)"/.exec(block);

    assert.notEqual(match, null, `the ${prefix} block sets no Cache-Control`);

    return match[1];
}

function cacheControlOfHashedMedia() {
    const start = CACHE_CONF.indexOf('location ~* "^/assets/');

    assert.notEqual(start, -1, 'cache.conf has no hashed-media location block');

    const block = CACHE_CONF.slice(start, CACHE_CONF.indexOf('\n    }', start));
    const match = /add_header\s+Cache-Control\s+"([^"]+)"/.exec(block);

    assert.notEqual(match, null, 'the hashed-media block sets no Cache-Control');

    return match[1];
}

function maxAge(value) {
    const match = /(?:^|[\s,])max-age=(\d+)/.exec(value);

    assert.notEqual(match, null, `no max-age in "${value}"`);

    return Number(match[1]);
}

describe('range-origin mirrors the committed nginx policy', () => {
    it('compresses at the level and floor gzip.conf sets', () => {
        assert.equal(policy().gzipLevel, Number(directive(GZIP_CONF, 'gzip_comp_level')));
        assert.equal(policy().gzipMinLength, Number(directive(GZIP_CONF, 'gzip_min_length')));
    });

    it('compresses exactly the types gzip.conf lists, plus the text/html it leaves implicit', () => {
        const expected = [...gzipTypes(), 'text/html'].sort();

        assert.deepEqual([...policy().gzipTypes].sort(), expected);
    });

    it('gives hashed build output the immutable year cache.conf gives it', () => {
        const served = policy().cacheControl.build;
        const committed = cacheControlOf('/build/');

        assert.equal(maxAge(served), maxAge(committed));
        assert.equal(served.includes('immutable'), committed.includes('immutable'));
    });

    it('gives content-hashed media the immutable year cache.conf gives it', () => {
        const served = policy().cacheControl.hashedMedia;
        const committed = cacheControlOfHashedMedia();

        assert.equal(maxAge(served), maxAge(committed));
        assert.equal(served.includes('immutable'), committed.includes('immutable'));
        assert.notEqual(maxAge(served), maxAge(policy().cacheControl.unhashed));
    });

    it('keeps every content-hashed file of the manifest, pictures included, under the year rule', () => {
        const rule = new RegExp(/location ~\* "(\^\/assets\/[^"]+)" \{/.exec(CACHE_CONF)[1], 'i');
        const manifest = JSON.parse(readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../public/assets/media-manifest.json'), 'utf8'));
        const files = Object.values(manifest).map((file) => `/assets/${file}`);

        assert.ok(files.some((file) => file.endsWith('.webp')));
        assert.deepEqual(files.filter((file) => ! rule.test(file)), []);
        assert.ok(! rule.test('/assets/tug-of-war/main-still.webp'));
    });

    it('gives unhashed media the browser day cache.conf gives it, and no edge TTL', () => {
        const served = policy().cacheControl.unhashed;
        const committed = cacheControlOf('/assets/');

        assert.equal(maxAge(served), maxAge(committed));
        assert.match(committed, /s-maxage=/);
        assert.doesNotMatch(served, /s-maxage=/);
    });
});

describe('cache.conf serves the web app manifest', () => {
    const start = CACHE_CONF.indexOf('location = /manifest.webmanifest {');
    const block = CACHE_CONF.slice(start, CACHE_CONF.indexOf('\n}', start));

    it('as application/manifest+json', () => {
        assert.notEqual(start, -1, 'cache.conf has no location block for the manifest');
        assert.match(block, /types\s*\{\s*application\/manifest\+json\s+webmanifest;\s*\}/);
    });

    it('for one browser hour, and has the deployed host checked for both', () => {
        const script = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../scripts/verify-cache-headers.sh'), 'utf8');

        assert.match(block, /add_header Cache-Control "public, max-age=3600";/);
        assert.match(script, /^check "\/manifest\.webmanifest" "public, max-age=3600" "revalidator" "application\/manifest\+json"$/m);
    });
});

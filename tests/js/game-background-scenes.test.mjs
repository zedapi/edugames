import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync } from 'node:fs';
import { createBrush } from '../../resources/js/game-background/draw.js';
import { SCENES } from '../../resources/js/game-background/scenes.js';

const KEYS = ['meadow', 'ocean', 'space', 'forest', 'tulips', 'samarkand', 'courtyard', 'khiva', 'peacock', 'steppe', 'canyon', 'tea'];
const FILES = readdirSync(new URL('../../resources/images/game-scenes/', import.meta.url))
    .filter((name) => name.endsWith('.webp'))
    .map((name) => name.slice(0, -5));
const VIEWS = [
    { tall: false, width: 1366, height: 768, plate: [1536, 864] },
    { tall: true, width: 390, height: 844, plate: [864, 1536] },
];

const recordingContext = (calls) => {
    const gradient = { addColorStop() {} };
    const state = {};
    return new Proxy(state, {
        get(target, key) {
            if (key in target) return target[key];
            return (...args) => {
                for (const value of args) {
                    if (typeof value === 'number') assert.ok(Number.isFinite(value), `${String(key)} got ${value}`);
                }
                calls.push(key);
                return key.startsWith('create') ? gradient : undefined;
            };
        },
    });
};

const image = (width, height) => ({ complete: true, naturalWidth: width, naturalHeight: height });

const stageFor = (view, calls, asked) => ({
    ctx: recordingContext(calls),
    width: view.width,
    height: view.height,
    tall: view.tall,
    plate: image(...view.plate),
    part: (name) => {
        asked.add(name);
        return image(200, 120);
    },
    canvas: () => ({ getContext: () => recordingContext([]) }),
});

test('the table holds exactly the twelve scenes', () => {
    assert.deepEqual(Object.keys(SCENES).sort(), [...KEYS].sort());
});

test('every named part has a file and every file is named', () => {
    const named = new Set(Object.values(SCENES).flatMap((scene) => [...scene.parts, ...(scene.tallParts ?? [])]));
    assert.deepEqual([...named].sort(), [...FILES].sort());
});

test('every still time is a finite number', () => {
    for (const [key, scene] of Object.entries(SCENES)) {
        assert.ok(Number.isFinite(scene.still), key);
    }
});

for (const view of VIEWS) {
    test(`every scene draws ${view.tall ? 'tall' : 'wide'} and asks only for the parts it lists`, () => {
        for (const [key, scene] of Object.entries(SCENES)) {
            const calls = [];
            const asked = new Set();
            const brush = createBrush(stageFor(view, calls, asked));
            const times = [scene.still, ...Array.from({ length: 40 }, (_, i) => i * 1.73)];
            for (const t of times) {
                assert.doesNotThrow(() => scene.draw(brush, t), `${key} at ${t}`);
            }
            assert.ok(calls.length > 0, `${key} drew nothing`);
            const listed = (view.tall && scene.tallParts) || scene.parts;
            assert.deepEqual([...asked].filter((name) => !listed.includes(name)), [], key);
        }
    });
}

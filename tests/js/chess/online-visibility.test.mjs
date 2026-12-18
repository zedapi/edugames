import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readVisible} from '../../../resources/chess/online-kit.js';

function withStore(entries) {
    globalThis.window = {localStorage: {getItem: (key) => (key in entries ? entries[key] : null)}};
}

test('an absent stored choice keeps the player out of the lobby list', () => {
    withStore({});
    assert.equal(readVisible('chess-hub-visible'), false);
});

test('only an explicit opt-in lists the player', () => {
    withStore({'chess-hub-visible': '1'});
    assert.equal(readVisible('chess-hub-visible'), true);
    withStore({'chess-hub-visible': '0'});
    assert.equal(readVisible('chess-hub-visible'), false);
});

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {
    PHRASES, PROVISIONAL_GAMES, QUEUE_CONTROLS, REASONS, REPORT_REASONS, ROOM_CONTROLS, ratingSummary, reasonKey,
} from '../../../resources/chess/online-logic.js';

const contract = JSON.parse(readFileSync(fileURLToPath(new URL('../../Fixtures/chess/contract.json', import.meta.url)), 'utf8'));

test('browser phrase and report lists equal the contract', () => {
    assert.deepEqual(PHRASES, contract.phrases);
    assert.deepEqual(REPORT_REASONS, contract.report_reasons);
});

test('browser control lists equal the contract', () => {
    assert.deepEqual(QUEUE_CONTROLS, contract.queue_controls);
    assert.deepEqual(ROOM_CONTROLS, Object.keys(contract.controls));
});

test('browser reason list and provisional count equal the contract', () => {
    assert.deepEqual(REASONS, contract.reasons);
    assert.equal(PROVISIONAL_GAMES, contract.provisional_games);
    contract.reasons.forEach((reason) => {
        assert.equal(reasonKey('win', reason), `reasons.win.${reason}`);
    });
    assert.equal(reasonKey('win', 'brand-new'), 'reasons.win.aborted');
});

test('every contract rating note is shown as a note', () => {
    contract.rating_notes.forEach((note) => {
        assert.deepEqual(ratingSummary(note, null), {kind: 'note', note});
    });
});

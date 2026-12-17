import {test} from 'node:test';
import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';

test('level 1 beats a random mover and every level beats the one below by 70 to 98 percent, 200 games each and 100 against level 6', {skip: process.env.CHESS_LADDER === '1' ? false : 'set CHESS_LADDER=1: takes about two minutes on 9 processes'}, () => {
    const result = spawnSync(process.execPath, ['scripts/chess/bot-ladder.mjs', '--games=200', '--workers=9', '--seed=1', '--games6=100', '--max=98'], {encoding: 'utf8'});
    assert.equal(result.status, 0, result.stdout);
    assert.equal((result.stdout.match(/, ok$/gm) || []).length, 6, result.stdout);
});

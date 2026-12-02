import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

/**
 * The invite link is the only thing that reaches the opened-invite event, so the room mode
 * it has to carry is asserted against the shipped builder, not a copy of it.
 */

const read = (relative) => readFileSync(new URL(`../../${relative}`, import.meta.url), 'utf8');

const block = (relative, from, to) => {
    const source = read(relative);
    const start = source.indexOf(from);
    const end = source.indexOf(to, start);

    assert.ok(start !== -1 && end > start, `${relative}: ${from.trim().slice(0, 40)} not found`);

    return source.slice(start, end);
};

const slice = block(
    'resources/game-online/script.js',
    '  function inviteRoomMode() {',
    '  function buildWatchUrl(token) {',
);

const linkBuilders = (roomState, mainUrl = '/uz/games/online') => {
    const context = {
        cfg: { mainUrl },
        state: { roomState },
        window: { location: { origin: 'https://edugames.uz' } },
        URL,
    };

    vm.runInNewContext(slice, context);

    return context;
};

const buildInviteUrl = (roomState, mainUrl = '/uz/games/online') =>
    linkBuilders(roomState, mainUrl).buildInviteUrl('abcdef123456');

const buildRoomShareUrl = (roomState, mainUrl = '/uz/games/online') =>
    linkBuilders(roomState, mainUrl).buildRoomShareUrl('123456');

describe('the online room invite link', () => {
    it('carries the room mode so an opened invite can be grouped by it', () => {
        assert.equal(
            buildInviteUrl({ mode: 'math' }),
            'https://edugames.uz/uz/games/online?invite=abcdef123456&m=math',
        );
        assert.equal(
            buildInviteUrl({ mode: 'subject' }),
            'https://edugames.uz/uz/games/online?invite=abcdef123456&m=subject',
        );
    });

    it('leaves the mode out rather than guessing one when the room state does not carry it', () => {
        for (const roomState of [null, {}, { mode: '' }, { mode: 'quiz' }]) {
            assert.equal(
                buildInviteUrl(roomState),
                'https://edugames.uz/uz/games/online?invite=abcdef123456',
            );
        }
    });

    it('keeps the invite token first on the fallback path a bad base url takes', () => {
        assert.equal(
            buildInviteUrl({ mode: 'math' }, 'http://[/uz/games/online'),
            'https://edugames.uzhttp://[/uz/games/online?invite=abcdef123456&m=math',
        );
    });

    // The Share button builds this one, and it is the link a host on a phone actually sends.
    it('puts the same mode on the room-code link the Share button builds', () => {
        assert.equal(
            buildRoomShareUrl({ mode: 'math' }),
            'https://edugames.uz/uz/games/online?code=123456&m=math',
        );
        assert.equal(
            buildRoomShareUrl({ mode: 'subject' }),
            'https://edugames.uz/uz/games/online?code=123456&m=subject',
        );
        assert.equal(
            buildRoomShareUrl({ mode: 'quiz' }),
            'https://edugames.uz/uz/games/online?code=123456',
        );
    });

    it('keeps the room code first on the fallback path a bad base url takes', () => {
        assert.equal(
            buildRoomShareUrl({ mode: 'math' }, 'http://[/uz/games/online'),
            'https://edugames.uzhttp://[/uz/games/online?code=123456&m=math',
        );
    });

    it('ships no console call', () => {
        assert.equal(/console\s*\./.test(slice), false);
    });
});

import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { loadOnlineQuizFunctions, onlineQuizSource } from './support/online-quiz-source.mjs';

function harness(role) {
    const classes = new Set(['hidden']);
    const finalReason = {
        innerHTML: '',
        classList: {
            toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        },
    };
    const functions = loadOnlineQuizFunctions(['renderFinalReason', 'finalReasonKey', 'limitHours', 'escapeHtml'], {
        el: { finalReason },
        state: { role },
        tr: (key, replacements) => `[${key}${replacements && replacements.hours ? ` ${replacements.hours} h` : ''}]`,
        icon: (name) => `<i data-icon="${name}"></i>`,
    });

    return { ...functions, finalReason };
}

describe('online quiz final screen reason', () => {
    it('tells the host and the players why a room ended on its own', () => {
        const cases = {
            lobby_ttl: 'room_end_reason_lobby_ttl',
            idle_timeout: 'room_end_reason_idle_timeout',
            hard_cap: 'room_end_reason_hard_cap_unknown',
        };

        for (const role of ['host', 'player']) {
            for (const [reason, key] of Object.entries(cases)) {
                const { renderFinalReason, finalReason } = harness(role);
                renderFinalReason({ status: 'finished', statusReason: reason });

                assert.equal(finalReason.classList.contains('hidden'), false, role + ':' + reason);
                assert.match(finalReason.innerHTML, new RegExp(`\\[${key}\\]`), role + ':' + reason);
                assert.match(finalReason.innerHTML, /data-icon="toast-info"/);
            }
        }
    });

    it('tells the players the host opened a new room, and the host that it did', () => {
        for (const reason of ['superseded', 'host_switched_room']) {
            assert.equal(harness('player').finalReasonKey({ statusReason: reason }), 'room_closed');
            assert.equal(harness('host').finalReasonKey({ statusReason: reason }), 'room_end_reason_new_room_host');
        }
    });

    it('states the hours of the cap the room reached, and leaves the number out when the server sends none', () => {
        for (const role of ['host', 'player']) {
            const { renderFinalReason, finalReason } = harness(role);

            renderFinalReason({ status: 'finished', statusReason: 'hard_cap', statusLimitMinutes: 180 });
            assert.match(finalReason.innerHTML, /\[room_end_reason_hard_cap 3 h\]/, role);

            for (const limit of [undefined, null, 0, 'NaN', -180]) {
                renderFinalReason({ status: 'finished', statusReason: 'hard_cap', statusLimitMinutes: limit });
                assert.match(finalReason.innerHTML, /\[room_end_reason_hard_cap_unknown\]/, role + ':' + limit);
                assert.doesNotMatch(finalReason.innerHTML, /NaN/);
            }
        }
    });

    it('tells the players the host left or lost the connection, and the host that every player left', () => {
        for (const reason of ['host_disconnect_timeout', 'host_left']) {
            assert.equal(harness('player').finalReasonKey({ statusReason: reason }), 'room_end_reason_host_gone', reason);
            assert.equal(harness('host').finalReasonKey({ statusReason: reason }), '', reason);
        }
        assert.equal(harness('host').finalReasonKey({ statusReason: 'all_players_left' }), 'room_end_reason_all_players_left');
        assert.equal(harness('player').finalReasonKey({ statusReason: 'all_players_left' }), '');

        const { renderFinalReason, finalReason } = harness('player');
        renderFinalReason({ status: 'finished', statusReason: 'host_disconnect_timeout' });
        assert.equal(finalReason.classList.contains('hidden'), false);
        assert.match(finalReason.innerHTML, /\[room_end_reason_host_gone\]/);
    });

    it('adds no reason when the game was completed or the host ended it', () => {
        for (const role of ['host', 'player']) {
            for (const reason of ['completed', 'host_end', '']) {
                const { renderFinalReason, finalReason } = harness(role);
                renderFinalReason({ status: 'finished', statusReason: reason });

                assert.equal(finalReason.classList.contains('hidden'), true, role + ':' + reason);
                assert.equal(finalReason.innerHTML, '');
            }
        }

        const { renderFinalReason, finalReason } = harness('host');
        renderFinalReason({ statusReason: 'idle_timeout' });
        renderFinalReason(null);
        assert.equal(finalReason.classList.contains('hidden'), true);
    });

    it('renders the reason on every finished state and clears it on any other', () => {
        const source = onlineQuizSource();

        assert.match(source, /closeEndConfirmModal\(\);\s*renderFinalReason\(packet\);\s*if \(el\.final\) el\.final\.classList\.remove\("hidden"\);/);
        assert.match(source, /\} else if \(el\.final\) \{\s*renderFinalReason\(null\);/);
        assert.doesNotMatch(source, /reason === "room_closed"/);
    });
});

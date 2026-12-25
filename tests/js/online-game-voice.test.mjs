import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { functionSource } from './support/online-quiz-source.mjs';

const source = readFileSync(new URL('../../resources/game-online/script.js', import.meta.url), 'utf8');

const NAMES = [
    'isVoiceAllowed',
    'updateVoiceControls',
    'clearVoiceRemoteAudio',
    'stopVoicePeerConnection',
    'stopVoiceLocalStream',
    'emitVoiceToggle',
    'requestVoicePermission',
    'ensureVoiceLocalStream',
    'syncVoiceFromRoom',
    'disableVoice',
    'enableVoice',
];

function node() {
    const classes = new Set(['hidden']);

    return {
        disabled: false,
        classList: {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        },
    };
}

function room(voiceAllowed, own = {}) {
    return {
        visibility: 'private',
        opponentType: 'human',
        voiceAllowed,
        players: {
            host: { connected: true, voiceEnabled: false, ...own },
            guest: { connected: true, voiceEnabled: false },
        },
    };
}

function page({ answer = { ok: true }, voiceAllowed = true, onMicrophone = () => {} } = {}) {
    const log = [];
    const alerts = [];
    const track = { stopped: false, stop() { this.stopped = true; } };
    const els = { voiceControls: node(), voiceToggleBtn: node() };
    const state = {
        roomCode: '123456',
        roomState: room(voiceAllowed),
        spectatorMode: false,
        voiceSupported: true,
        voiceEnabled: false,
        peerVoiceEnabled: false,
        voiceBusy: false,
        voicePc: null,
        voiceLocalStream: null,
        socket: { connected: true },
    };
    const respond = (payload) => (typeof answer === 'function' ? answer(payload) : answer);
    state.socket.emit = (event, payload, done) => {
        log.push(`${event}:${payload.enabled}`);
        done(respond(payload));
    };
    state.socket.timeout = () => ({
        emit: (event, payload, done) => {
            log.push(`${event}:${payload.enabled}`);
            const reply = respond(payload);
            if (reply) done(null, reply);
            else done(new Error('timeout'));
        },
    });
    const scope = {
        state,
        els,
        LOBBY_ACK_TIMEOUT_MS: 8000,
        navigator: {
            mediaDevices: {
                getUserMedia: async () => {
                    log.push('microphone');
                    onMicrophone(state);
                    return { getTracks: () => [track] };
                },
            },
        },
        getYouSide: () => 'host',
        isPlayerSide: (side) => side === 'host' || side === 'guest',
        ensureVoicePeerConnection: () => log.push('peer'),
        maybeStartVoiceOffer: () => {},
        setVoiceStatus: () => {},
        setIconOnly: () => {},
        showAlert: (type, message) => alerts.push(message),
    };
    const body = `${NAMES.map((name) => functionSource(source, name)).join('\n')}\nreturn { ${NAMES.join(', ')} };`;
    const functions = new Function(...Object.keys(scope), body)(...Object.values(scope));

    return { ...functions, state, els, log, alerts, track };
}

const REFUSAL = "Ovozli aloqa uchun ikkala o'yinchi ham hisobiga kirgan bo'lishi kerak.";

test('the voice button is offered only when the room allows voice', () => {
    for (const [allowed, hidden] of [[true, false], [false, true], [null, true]]) {
        const game = page({ voiceAllowed: allowed });
        game.updateVoiceControls();
        assert.equal(game.els.voiceControls.classList.contains('hidden'), hidden);
        assert.equal(game.els.voiceToggleBtn.disabled, hidden);
    }
});

test('the microphone is asked for after the server allowed voice', async () => {
    const game = page();
    await game.enableVoice();
    assert.deepEqual(game.log, ['voice:toggle:false', 'microphone', 'peer', 'voice:toggle:true']);
    assert.equal(game.state.voiceEnabled, true);
    assert.equal(game.state.voiceBusy, false);
    assert.equal(game.track.stopped, false);
});

for (const [name, answer, message] of [
    ['a refusal', { ok: false, error: REFUSAL }, REFUSAL],
    ['no answer', null, 'Voice yoqilmadi.'],
]) {
    test(`the microphone is not asked for after ${name}`, async () => {
        const game = page({ answer });
        await game.enableVoice();
        assert.deepEqual(game.log, ['voice:toggle:false']);
        assert.deepEqual(game.alerts, [message]);
        assert.equal(game.state.voiceEnabled, false);
        assert.equal(game.state.voiceBusy, false);
    });
}

test('a page that knows voice is not allowed asks for nothing', async () => {
    const game = page({ voiceAllowed: false });
    await game.enableVoice();
    assert.deepEqual(game.log, []);
    assert.equal(game.state.voiceBusy, false);
});

test('a seat that changes while the microphone is being granted turns it off again', async () => {
    const game = page({ onMicrophone: (state) => { state.roomState = room(false); } });
    await game.enableVoice();
    assert.deepEqual(game.log, ['voice:toggle:false', 'microphone']);
    assert.equal(game.track.stopped, true);
    assert.equal(game.state.voiceLocalStream, null);
    assert.equal(game.state.voiceEnabled, false);
});

test('voice that is on stops when a seat without an account is taken', async () => {
    const game = page();
    await game.enableVoice();
    game.log.length = 0;
    game.state.roomState = room(false);
    game.syncVoiceFromRoom(game.state.roomState);
    assert.equal(game.state.voiceEnabled, false);
    assert.equal(game.track.stopped, true);
    assert.deepEqual(game.log, []);
    assert.equal(game.els.voiceControls.classList.contains('hidden'), true);

    game.state.roomState = room(true);
    game.syncVoiceFromRoom(game.state.roomState);
    assert.equal(game.els.voiceControls.classList.contains('hidden'), false);
    assert.equal(game.state.voiceEnabled, false);
});

import {test} from 'node:test';
import assert from 'node:assert/strict';
import {SOCKET_LOST, TOKEN_FAILED, createLiveSession, wordsText} from '../../resources/js/speech/live-socket.js';

class FakeSocket {
    constructor(url) {
        this.url = url;
        this.readyState = 0;
        this.sent = [];
        this.closed = false;
    }

    send(payload) {
        this.sent.push(payload);
    }

    close() {
        this.closed = true;
        this.readyState = 3;
    }

    accept() {
        this.readyState = 1;
        if (this.onopen) {
            this.onopen();
        }
    }

    deliver(body) {
        if (this.onmessage) {
            this.onmessage({data: JSON.stringify(body)});
        }
    }

    drop() {
        this.readyState = 3;
        if (this.onclose) {
            this.onclose();
        }
    }
}

function harness({tokens = ['t1', 't2', 't3'], attempts = 2, socketThrows = false, mint = null} = {}) {
    const made = [];
    const events = [];
    const minted = [];
    const session = createLiveSession({
        url: 'wss://example.test/speech/v1/stt/live',
        language: 'uz',
        attempts,
        mint: mint ?? (async () => {
            const next = tokens.shift();
            if (next === undefined) {
                throw Object.assign(new Error('no token'), {code: 'speech_unavailable'});
            }
            minted.push(next);

            return next;
        }),
        socketFactory: (url) => {
            if (socketThrows) {
                throw new SyntaxError('insecure url');
            }

            const socket = new FakeSocket(url);
            made.push(socket);

            return socket;
        },
        handlers: {
            onReady: () => events.push('ready'),
            onPartial: (text) => events.push(`partial:${text}`),
            onCommit: (text) => events.push(`commit:${text}`),
            onReplace: (text) => events.push(`replace:${text}`),
            onFinal: () => events.push('final'),
            onDropped: () => events.push('dropped'),
            onRefused: (code) => events.push(`refused:${code}`),
        },
    });

    return {session, made, events, minted};
}

test('the joined word carries no space before it', () => {
    assert.equal(wordsText([{text: 'qizil'}, {text: '-oq', join: true}, {text: 'rangda'}]), 'qizil-oq rangda');
});

test('the handshake carries the minted token and the language', async () => {
    const {session, made, minted} = harness();
    await session.start();
    made[0].accept();
    assert.deepEqual(JSON.parse(made[0].sent[0]), {
        token: 't1',
        language: 'uz',
        script: 'latin',
        apostrophe: 'ascii',
    });
    assert.deepEqual(minted, ['t1']);
});

test('frames wait for ready and then go in order', async () => {
    const {session, made} = harness();
    await session.start();
    made[0].accept();
    session.send(new Uint8Array([1]).buffer);
    session.send(new Uint8Array([2]).buffer);
    assert.equal(made[0].sent.length, 1);
    made[0].deliver({type: 'ready'});
    assert.equal(made[0].sent.length, 3);
    session.send(new Uint8Array([3]).buffer);
    assert.equal(made[0].sent.length, 4);
});

test('the three word events reach their handlers as text', async () => {
    const {session, made, events} = harness();
    await session.start();
    made[0].accept();
    made[0].deliver({type: 'ready'});
    made[0].deliver({type: 'partial', open: [{text: 'bir'}], tail: [{text: 'ikki'}]});
    made[0].deliver({type: 'commit', words: [{text: 'bir'}, {text: 'ikki'}]});
    made[0].deliver({type: 'replace', words: [{text: 'bir'}]});
    assert.deepEqual(events, ['ready', 'partial:bir ikki', 'commit:bir ikki', 'replace:bir']);
});

test('a drop mints a new token for the session that follows it', async () => {
    const {session, made, events, minted} = harness();
    await session.start();
    made[0].accept();
    made[0].deliver({type: 'ready'});
    made[0].drop();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(minted, ['t1', 't2']);
    assert.equal(made.length, 2);
    assert.ok(events.includes('dropped'));
    assert.ok(!events.some((event) => event.startsWith('refused')));
});

test('the second drop refuses instead of reconnecting again', async () => {
    const {session, made, events} = harness();
    await session.start();
    made[0].accept();
    made[0].deliver({type: 'ready'});
    made[0].drop();
    await new Promise((resolve) => setTimeout(resolve, 0));
    made[1].accept();
    made[1].deliver({type: 'ready'});
    made[1].drop();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(made.length, 2);
    assert.ok(events.includes(`refused:${SOCKET_LOST}`));
});

test('a mint that fails opens no socket at all', async () => {
    const {session, made, events} = harness({tokens: []});
    await session.start();
    assert.equal(made.length, 0);
    assert.deepEqual(events, ['refused:speech_unavailable']);
});

test('a mint that answers nothing is a token failure', async () => {
    const {session, made, events} = harness({tokens: ['']});
    await session.start();
    assert.equal(made.length, 0);
    assert.deepEqual(events, [`refused:${TOKEN_FAILED}`]);
});

test('an error message refuses with its own code and does not reconnect', async () => {
    const {session, made, events} = harness();
    await session.start();
    made[0].accept();
    made[0].deliver({type: 'error', code: 'OVERLOADED', retry_after: 3});
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(made.length, 1);
    assert.deepEqual(events, ['refused:overloaded']);
});

test('the end message closes without a refusal', async () => {
    const {session, made, events} = harness();
    await session.start();
    made[0].accept();
    made[0].deliver({type: 'ready'});
    session.end();
    assert.deepEqual(JSON.parse(made[0].sent[1]), {type: 'end'});
    made[0].deliver({type: 'final', text: 'bir ikki', usage: {audio_seconds: 2}});
    made[0].drop();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.ok(events.includes('final'));
    assert.ok(!events.some((event) => event.startsWith('refused')));
    assert.equal(made.length, 1);
});

test('a socket the browser refuses to construct is a refusal, not a rejection', async () => {
    // The policy or the scheme can make the constructor throw: an unhandled rejection
    // would leave the microphone open with the run going and nothing said.
    const {session, events} = harness({socketThrows: true});

    assert.equal(await session.start(), false);
    assert.deepEqual(events, [`refused:${SOCKET_LOST}`]);
});

test('a session stopped while its token was on the way opens no socket', async () => {
    const {session, made, events} = harness();
    const started = session.start();
    session.stop();

    assert.equal(await started, false);
    assert.equal(made.length, 0);
    assert.deepEqual(events, []);
});

test('a token refused after the session was stopped is announced to nobody', async () => {
    let refuse = null;
    const {session, events} = harness({mint: () => new Promise((resolve, reject) => {
        refuse = reject;
    })});
    const started = session.start();
    session.stop();
    refuse(new Error('late'));

    assert.equal(await started, false);
    assert.deepEqual(events, []);
});

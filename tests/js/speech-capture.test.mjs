import {test} from 'node:test';
import assert from 'node:assert/strict';
import {
    MIC_ABSENT,
    MIC_BLOCKED_BY_POLICY,
    MIC_DENIED,
    startCapture,
} from '../../resources/js/speech/capture.js';

class FakeTrack {
    constructor() {
        this.stopped = false;
    }

    stop() {
        this.stopped = true;
    }
}

function fakeStream() {
    const track = new FakeTrack();

    return {track, stream: {getTracks: () => [track]}};
}

function fakeContext({worklet = true} = {}) {
    const context = {
        state: 'suspended',
        closed: false,
        resumed: false,
        connected: [],
        audioWorklet: {
            modules: [],
            addModule: async (url) => {
                if (!worklet) {
                    throw Object.assign(new Error('blocked'), {name: 'AbortError'});
                }
                context.audioWorklet.modules.push(url);
            },
        },
        createMediaStreamSource: () => ({connect: (node) => context.connected.push(node)}),
        resume: async () => {
            context.resumed = true;
            context.state = 'running';
        },
        close: async () => {
            context.closed = true;
        },
    };

    return context;
}

function installNode(posted = []) {
    globalThis.AudioWorkletNode = class {
        constructor(context, name, options) {
            this.context = context;
            this.name = name;
            this.options = options;
            this.disconnected = false;
            this.port = {
                postMessage: (message) => posted.push(message),
                onmessage: null,
            };
        }

        disconnect() {
            this.disconnected = true;
        }
    };

    return posted;
}

test('a refused microphone carries the denial code and keeps no track', async () => {
    const media = {
        getUserMedia: async () => {
            throw Object.assign(new Error('no'), {name: 'NotAllowedError'});
        },
    };
    await assert.rejects(
        () => startCapture({media, policyAllowed: true, contextFactory: fakeContext, moduleUrl: 'worklet.js'}),
        (error) => error.code === MIC_DENIED,
    );
});

test('the same refusal reads as a policy block when the page did not ask for the microphone', async () => {
    const media = {
        getUserMedia: async () => {
            throw Object.assign(new Error('no'), {name: 'NotAllowedError'});
        },
    };
    await assert.rejects(
        () => startCapture({media, policyAllowed: false, contextFactory: fakeContext, moduleUrl: 'worklet.js'}),
        (error) => error.code === MIC_BLOCKED_BY_POLICY,
    );
});

test('a device that is not there is its own code', async () => {
    const media = {
        getUserMedia: async () => {
            throw Object.assign(new Error('none'), {name: 'NotFoundError'});
        },
    };
    await assert.rejects(
        () => startCapture({media, policyAllowed: true, contextFactory: fakeContext, moduleUrl: 'worklet.js'}),
        (error) => error.code === MIC_ABSENT,
    );
});

test('a browser with no media support refuses before it asks', async () => {
    await assert.rejects(
        () => startCapture({media: null, contextFactory: fakeContext, moduleUrl: 'worklet.js'}),
        (error) => error.code === MIC_ABSENT,
    );
});

test('a frame reaches the caller and the stop releases the microphone', async () => {
    const posted = [];
    installNode(posted);
    const {track, stream} = fakeStream();
    const context = fakeContext();
    const frames = [];
    const capture = await startCapture({
        media: {getUserMedia: async () => stream},
        contextFactory: () => context,
        moduleUrl: 'worklet.js',
        onFrame: (frame) => frames.push(frame),
    });
    assert.ok(capture.open);
    assert.equal(context.resumed, true);
    assert.deepEqual(context.audioWorklet.modules, ['worklet.js']);
    const node = context.connected[0];
    node.port.onmessage({data: new Int16Array([1, 2, 3]).buffer});
    assert.equal(frames.length, 1);
    capture.stop();
    assert.equal(track.stopped, true);
    assert.equal(node.disconnected, true);
    assert.equal(context.closed, true);
    assert.deepEqual(posted, ['stop']);
    assert.ok(!capture.open);
});

test('a worklet that will not load releases the microphone it had already opened', async () => {
    installNode();
    const {track, stream} = fakeStream();
    const context = fakeContext({worklet: false});
    await assert.rejects(
        () => startCapture({
            media: {getUserMedia: async () => stream},
            contextFactory: () => context,
            moduleUrl: 'worklet.js',
        }),
        (error) => error.code === MIC_ABSENT,
    );
    assert.equal(track.stopped, true);
    assert.equal(context.closed, true);
});

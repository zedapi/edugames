export const MIC_DENIED = 'mic_denied';
export const MIC_BLOCKED_BY_POLICY = 'mic_blocked_by_policy';
export const MIC_ABSENT = 'mic_absent';

export class CaptureRefused extends Error {
    constructor(code) {
        super(code);
        this.code = code;
    }
}

function refusalFor(error, policyAllowed) {
    const name = error && error.name ? error.name : '';

    if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') {
        return policyAllowed ? MIC_DENIED : MIC_BLOCKED_BY_POLICY;
    }

    return MIC_ABSENT;
}

export async function startCapture({
    frameMs = 100,
    targetRate = 16000,
    policyAllowed = true,
    onFrame,
    media = typeof navigator !== 'undefined' ? navigator.mediaDevices : null,
    contextFactory = (rate) => new (window.AudioContext || window.webkitAudioContext)({sampleRate: rate}),
    moduleUrl,
} = {}) {
    if (!media || typeof media.getUserMedia !== 'function' || !moduleUrl) {
        throw new CaptureRefused(MIC_ABSENT);
    }

    let stream;
    try {
        stream = await media.getUserMedia({
            audio: {channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true},
            video: false,
        });
    } catch (error) {
        throw new CaptureRefused(refusalFor(error, policyAllowed));
    }

    const release = () => stream.getTracks().forEach((track) => track.stop());

    let context;
    let node;
    try {
        context = contextFactory(targetRate);
        await context.audioWorklet.addModule(moduleUrl);
        const source = context.createMediaStreamSource(stream);
        node = new AudioWorkletNode(context, 'pcm-frame-processor', {
            numberOfInputs: 1,
            numberOfOutputs: 0,
            processorOptions: {frameMs, targetRate},
        });
        node.port.onmessage = (event) => {
            if (typeof onFrame === 'function') {
                onFrame(event.data);
            }
        };
        source.connect(node);
        if (context.state === 'suspended') {
            await context.resume();
        }
    } catch (error) {
        release();
        if (context && typeof context.close === 'function') {
            context.close().catch(() => {});
        }
        throw new CaptureRefused(refusalFor(error, policyAllowed));
    }

    let open = true;

    return {
        get open() {
            return open;
        },
        stop() {
            if (!open) {
                return;
            }
            open = false;
            if (node) {
                node.port.postMessage('stop');
                node.port.onmessage = null;
                node.disconnect();
            }
            release();
            if (context && typeof context.close === 'function') {
                context.close().catch(() => {});
            }
        },
    };
}

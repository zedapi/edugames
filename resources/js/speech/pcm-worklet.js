class PcmFrameProcessor extends AudioWorkletProcessor {
    constructor(options) {
        super();
        const settings = (options && options.processorOptions) || {};
        this.target = settings.targetRate || 16000;
        this.frame = Math.round((this.target * (settings.frameMs || 100)) / 1000);
        this.step = sampleRate / this.target;
        this.position = 0;
        this.buffer = new Int16Array(this.frame);
        this.filled = 0;
        this.tail = 0;
        this.stopped = false;
        this.port.onmessage = (event) => {
            if (event.data === 'stop') {
                this.stopped = true;
            }
        };
    }

    emit() {
        const frame = this.buffer.slice(0, this.filled);
        this.port.postMessage(frame.buffer, [frame.buffer]);
        this.filled = 0;
    }

    process(inputs) {
        if (this.stopped) {
            return false;
        }
        const channel = inputs[0] && inputs[0][0];
        if (!channel || channel.length === 0) {
            return true;
        }
        let index = this.position;
        while (index < channel.length) {
            const whole = Math.floor(index);
            const fraction = index - whole;
            const current = whole === 0 ? this.tail : channel[whole - 1];
            const next = channel[whole];
            const sample = current + (next - current) * fraction;
            const clamped = Math.max(-1, Math.min(1, sample));
            this.buffer[this.filled] = clamped < 0 ? clamped * 0x8000 : clamped * 0x7fff;
            this.filled += 1;
            if (this.filled === this.frame) {
                this.emit();
            }
            index += this.step;
        }
        this.position = index - channel.length;
        this.tail = channel[channel.length - 1];

        return true;
    }
}

registerProcessor('pcm-frame-processor', PcmFrameProcessor);

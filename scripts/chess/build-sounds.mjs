import {mkdirSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {mulberry32} from '../../resources/chess/bot-policy.js';

const RATE = 22050;
const outDir = process.argv[2] || 'public/assets/chess/sound';

function render(seconds, voices) {
    const samples = new Float32Array(Math.round(seconds * RATE));
    voices.forEach((voice) => voice(samples));
    return samples;
}

function tone({start = 0, length, frequency, to = frequency, gain = 0.5, decay = 6, attack = 0.004}) {
    return (samples) => {
        const first = Math.round(start * RATE);
        const count = Math.min(Math.round(length * RATE), samples.length - first);
        let phase = 0;
        for (let index = 0; index < count; index += 1) {
            const time = index / RATE;
            const progress = index / Math.max(1, count - 1);
            phase += (2 * Math.PI * (frequency + (to - frequency) * progress)) / RATE;
            const envelope = Math.min(1, time / attack) * Math.exp(-decay * time / length * 3);
            samples[first + index] += Math.sin(phase) * gain * envelope;
        }
    };
}

function click({start = 0, length, gain = 0.5, cutoff = 0.35, seed = 1}) {
    return (samples) => {
        const random = mulberry32(seed);
        const first = Math.round(start * RATE);
        const count = Math.min(Math.round(length * RATE), samples.length - first);
        let low = 0;
        for (let index = 0; index < count; index += 1) {
            low += cutoff * ((random() * 2 - 1) - low);
            const envelope = Math.exp(-7 * index / count);
            samples[first + index] += low * gain * envelope * 2;
        }
    };
}

const sounds = {
    move: render(0.1, [click({length: 0.05, gain: 0.55, cutoff: 0.4, seed: 3}), tone({length: 0.1, frequency: 210, to: 150, gain: 0.45, decay: 2})]),
    capture: render(0.16, [click({length: 0.09, gain: 0.8, cutoff: 0.6, seed: 5}), click({start: 0.035, length: 0.07, gain: 0.5, cutoff: 0.5, seed: 9}), tone({length: 0.16, frequency: 170, to: 100, gain: 0.55, decay: 1.6})]),
    check: render(0.26, [tone({length: 0.12, frequency: 740, gain: 0.35, decay: 1.4}), tone({start: 0.1, length: 0.16, frequency: 988, gain: 0.35, decay: 1.4}), click({length: 0.04, gain: 0.35, seed: 11})]),
    end: render(0.5, [tone({length: 0.2, frequency: 523, gain: 0.32, decay: 1.2}), tone({start: 0.12, length: 0.2, frequency: 659, gain: 0.32, decay: 1.2}), tone({start: 0.24, length: 0.26, frequency: 784, gain: 0.34, decay: 1.2})]),
};

function wav(samples) {
    let peak = 0;
    samples.forEach((value) => {
        peak = Math.max(peak, Math.abs(value));
    });
    const scale = peak > 0 ? 0.85 / peak : 1;
    const fadeLength = Math.min(samples.length, Math.round(0.006 * RATE));
    const buffer = Buffer.alloc(44 + samples.length * 2);
    buffer.write('RIFF', 0);
    buffer.writeUInt32LE(36 + samples.length * 2, 4);
    buffer.write('WAVEfmt ', 8);
    buffer.writeUInt32LE(16, 16);
    buffer.writeUInt16LE(1, 20);
    buffer.writeUInt16LE(1, 22);
    buffer.writeUInt32LE(RATE, 24);
    buffer.writeUInt32LE(RATE * 2, 28);
    buffer.writeUInt16LE(2, 32);
    buffer.writeUInt16LE(16, 34);
    buffer.write('data', 36);
    buffer.writeUInt32LE(samples.length * 2, 40);
    samples.forEach((value, index) => {
        const fade = Math.min(1, (samples.length - 1 - index) / fadeLength);
        const clipped = Math.max(-1, Math.min(1, value * scale * fade));
        buffer.writeInt16LE(Math.round(clipped * 32767), 44 + index * 2);
    });
    return buffer;
}

mkdirSync(outDir, {recursive: true});
Object.entries(sounds).forEach(([name, samples]) => {
    writeFileSync(join(outDir, `${name}.wav`), wav(samples));
});

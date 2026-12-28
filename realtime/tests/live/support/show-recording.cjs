"use strict";

const childProcess = require("node:child_process");

const RATE = 44100;
const [WIDE, HIGH] = [96, 54];
const THUMB = WIDE * HIGH;
const CELLS = 120;
const SEARCH_FRAMES = 12;
const AFTER_FRAMES = 15;
const run = (command, args) => childProcess.execFileSync(command, args, { maxBuffer: 2 ** 31 - 1 });

function timesOf(file, stream) {
  const args = ["-v", "error", "-select_streams", stream, "-show_entries", "packet=pts_time", "-of", "csv=p=0", file];
  return run("ffprobe", args).toString().trim().split("\n").map(Number.parseFloat).sort((left, right) => left - right);
}

function picturesOf(file, filter) {
  return run("ffmpeg", ["-v", "error", "-i", file, "-map", "0:v", "-vf", filter + ",format=gray", "-vsync", "passthrough", "-f", "rawvideo", "pipe:1"]);
}

function readRecording(file) {
  const thumbs = picturesOf(file, "scale=" + WIDE + ":" + HIGH + ":flags=area");
  const strips = picturesOf(file, "crop=1920:16:0:1064,scale=" + CELLS + ":1:flags=area");
  const sound = run("ffmpeg", ["-v", "error", "-i", file, "-map", "0:a", "-ac", "2", "-f", "s16le", "pipe:1"]);
  const left = new Float32Array(Math.floor(sound.length / 4));
  for (let sample = 0; sample < left.length; sample += 1) left[sample] = sound.readInt16LE(sample * 4);
  return { left, pictures: timesOf(file, "v"), strips, thumbs, voicesFrom: timesOf(file, "a")[0] };
}

function distance({ thumbs }, one, other) {
  let sum = 0;
  for (let at = 0; at < THUMB; at += 1) sum += Math.abs(thumbs[one * THUMB + at] - thumbs[other * THUMB + at]);
  return sum / THUMB;
}

function changeNear(recording, from) {
  let best = { frame: -1, size: 0 };
  for (let frame = Math.max(1, from); frame < Math.min(from + SEARCH_FRAMES, recording.pictures.length); frame += 1) {
    const size = distance(recording, frame, frame - 1);
    if (size > best.size) best = { frame, size };
  }
  return best;
}

function flashesAfter(recording, { frame }) {
  const until = Math.min(frame + AFTER_FRAMES, recording.pictures.length);
  let count = 0;
  for (let at = frame + 1; at < until; at += 1) if (distance(recording, at, frame - 1) < distance(recording, at, frame) / 2) count += 1;
  return count;
}

function codedFrames({ strips }) {
  let count = 0;
  for (let from = 0; from + CELLS <= strips.length; from += CELLS) {
    const row = strips.subarray(from, from + CELLS);
    if (Math.max(...row) - Math.min(...row) > 24) count += 1;
  }
  return count;
}

function loudestPart(clip) {
  const samples = clip.length / 4;
  const length = Math.min(samples, Math.round(RATE * 0.3));
  let best = { from: 0, energy: 0 };
  for (let from = 0; from + length <= Math.min(samples, RATE); from += 441) {
    let energy = 0;
    for (let sample = from; sample < from + length; sample += 4) energy += clip.readInt16LE(sample * 4) ** 2;
    if (energy > best.energy) best = { from, energy };
  }
  return { from: best.from, values: Float32Array.from({ length }, (_, index) => clip.readInt16LE((best.from + index) * 4)) };
}

function soundNear({ left, voicesFrom }, clip, second) {
  const { from, values } = loudestPart(clip);
  const centre = Math.round((second - voicesFrom) * RATE) + from;
  const own = Math.sqrt(values.reduce((sum, value) => sum + value * value, 0));
  let best = { lag: 0, match: 0 };
  const compare = (lag) => {
    const start = centre + lag;
    if (start < 0 || start + values.length > left.length) return;
    let product = 0;
    let energy = 0;
    for (let index = 0; index < values.length; index += 1) {
      product += values[index] * left[start + index];
      energy += left[start + index] ** 2;
    }
    const match = energy ? product / own / Math.sqrt(energy) : 0;
    if (match > best.match) best = { lag, match };
  };
  for (let lag = -RATE * 0.3; lag <= RATE * 0.3; lag += 1) compare(Math.round(lag));
  return { afterMs: (best.lag / RATE) * 1000, match: best.match };
}

module.exports = { changeNear, codedFrames, distance, flashesAfter, readRecording, soundNear };

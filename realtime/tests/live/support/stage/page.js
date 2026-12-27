"use strict";

const canvas = document.getElementById("stage");
const context = canvas.getContext("2d");
const SCENES = ["idle", "match", "result", "break", "end"];
let state = null;

function crc16(bytes) {
  let crc = 0xffff;
  bytes.forEach((byte) => {
    crc ^= byte << 8;
    for (let bit = 0; bit < 8; bit += 1) crc = crc & 0x8000 ? ((crc << 1) ^ 0x1021) & 0xffff : (crc << 1) & 0xffff;
  });
  return crc;
}

function codeOf(source) {
  const view = new DataView(new ArrayBuffer(15));
  view.setUint16(0, 0xed6a);
  view.setUint16(2, source.generation);
  view.setUint32(4, source.tick);
  view.setUint8(8, SCENES.indexOf(source.scene));
  view.setUint16(9, source.revision);
  view.setUint16(11, crc16(new Uint8Array(view.buffer, 0, 11)));
  view.setUint16(13, 0xaaaa);
  return new Uint8Array(view.buffer);
}

function paint() {
  requestAnimationFrame(paint);
  if (!state) return;
  context.fillStyle = "#f4f6ff";
  context.fillRect(0, 0, 1920, 1064);
  context.fillStyle = "#111111";
  context.font = "80px sans-serif";
  context.fillText(state.scene + "  tick " + state.tick, 80, 160);
  context.fillText("generation " + state.generation + "  revision " + state.revision, 80, 280);
  context.fillText(String(Math.round(performance.now())), 80, 400);
  if (state.match) {
    const { left, right } = state.match.sides;
    context.fillText(left.score + " : " + right.score + "   rope " + state.match.rope.position, 80, 560);
    context.fillText((left.question ? left.question.text : "") + "    " + (right.question ? right.question.text : ""), 80, 700);
  }
  codeOf(state).forEach((byte, index) => {
    for (let bit = 0; bit < 8; bit += 1) {
      context.fillStyle = byte & (0x80 >> bit) ? "#ffffff" : "#000000";
      context.fillRect((index * 8 + bit) * 16, 1064, 16, 16);
    }
  });
}

async function poll() {
  try {
    const answer = await fetch("/state", { signal: AbortSignal.timeout(400) });
    state = await answer.json();
  } catch (_) {
    document.title = "No answer";
  }
  setTimeout(poll, 100);
}

poll();
paint();

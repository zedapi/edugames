import { drawFrameCode, encodeFrameCode } from "../frame-code.js";

const GRAYS = { opening: 80, pair: 100, question: 60, answer: 220, result: 160, table: 130, closing: 190 };
const text = document.getElementById("state");
const block = document.getElementById("scene").getContext("2d", { alpha: false });
const strip = document.getElementById("frame-code").getContext("2d", { alpha: false });
let waiting = null;

function paint() {
  requestAnimationFrame(paint);
  if (!waiting) return;
  const state = waiting;
  waiting = null;
  const gray = GRAYS[state.scene];
  text.textContent = JSON.stringify(state, null, 1).slice(0, 2400);
  block.fillStyle = "rgb(" + [gray, gray, gray].join(",") + ")";
  block.fillRect(0, 0, 400, 400);
  drawFrameCode(strip, encodeFrameCode({ ...state, scene: state.ending ? 4 : 1 }));
}

setInterval(async () => {
  try {
    const answer = await fetch("/state", { cache: "no-store", signal: AbortSignal.timeout(400) });
    const state = await answer.json();
    if (state.v === 2) waiting = state;
  } catch {
    document.title = "No answer";
  }
}, 100);
paint();

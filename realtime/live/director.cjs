"use strict";

const RESULT_MS = 8000;
const BREAK_MS = 5000;

function createDirector(options) {
  const { mono, createMatch } = options;
  let index = 0;
  let match = null;
  let scene = "idle";
  let until = 0;

  function begin(at) {
    match = createMatch({ index, at });
    index += 1;
    scene = "match";
  }

  function advance(at) {
    if (scene === "idle") begin(at);
    for (;;) {
      if (scene === "match") {
        match.advance(at);
        if (match.finishedAt() === null) return;
        scene = "result";
        until = match.finishedAt() + RESULT_MS;
      }
      if (at < until) return;
      if (scene === "result") {
        scene = "break";
        match = null;
        until += BREAK_MS;
      } else {
        begin(until);
      }
    }
  }

  return {
    reset() {
      scene = "idle";
      match = null;
    },
    state(view, tick) {
      const at = mono();
      if (view.scene === "play") advance(at);
      const playing = view.scene === "play";
      const timed = playing && (scene === "result" || scene === "break");
      return {
        v: 1,
        generation: view.generation,
        tick: tick % 2 ** 32,
        revision: view.revision,
        scene: playing ? scene : view.scene,
        locale: view.locale || "uz",
        match: playing && match ? match.view(at) : null,
        nextInMs: timed ? Math.max(0, Math.round(until - at)) : null,
      };
    },
  };
}

module.exports = { RESULT_MS, BREAK_MS, createDirector };

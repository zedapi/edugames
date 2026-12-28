"use strict";

function walk(programme) {
  const scenes = [];
  let at = 0;
  while (at < programme.endsAt) {
    const state = programme.sceneAt(at);
    if (state.moment !== 0 || state.length <= 0) throw new Error("no scene begins at " + at);
    scenes.push({ at, state });
    at += state.length;
  }
  if (at !== programme.endsAt) throw new Error("the last scene ends at " + at);
  return scenes;
}

const named = (scenes, name) => scenes.filter(({ state }) => state.scene === name);

function readingOf({ text, options }) {
  if (options.every((option) => /^\d+ [+−×÷] \d+$/.test(option))) return 10000;
  return Math.min(6000, Math.max(3000, 2500 + 45 * Array.from(text + options.join("")).length));
}

module.exports = { named, readingOf, walk };

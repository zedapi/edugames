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

module.exports = { named, walk };

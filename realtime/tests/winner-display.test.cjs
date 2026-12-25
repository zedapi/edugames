const test = require("node:test");
const assert = require("node:assert/strict");

async function loadResolver() {
  return import("../../resources/game-online/winner-display.js").then(
    (module) => module.resolveDisplayedWinner,
  );
}

test("display winner preserves a forced server winner when scores are tied", async () => {
  const resolve = await loadResolver();
  assert.equal(resolve("host", 0, 0), "host");
  assert.equal(resolve("guest", 13, 15), "guest");
});

test("display winner falls back to scores only without a valid server winner", async () => {
  const resolve = await loadResolver();
  assert.equal(resolve("", 15, 13), "host");
  assert.equal(resolve("unknown", 3, 12), "guest");
  assert.equal(resolve(null, 4, 4), "draw");
});

test("display winner stays empty for a match that ended unfinished", async () => {
  const resolve = await loadResolver();
  assert.equal(resolve("", 15, 13, "unfinished"), "");
  assert.equal(resolve("", 4, 4, "unfinished"), "");
  assert.equal(resolve("", 15, 13, "time"), "host");
});

"use strict";

const { createHash } = require("node:crypto");

const WARM_UP = 12;

function createRandom(seed, label) {
  const digest = createHash("sha256").update(seed + "/" + label).digest();
  let [a, b, c, counter] = [0, 4, 8, 12].map((offset) => digest.readInt32LE(offset));

  function next() {
    const sum = (a + b + counter) | 0;
    counter = (counter + 1) | 0;
    a = b ^ (b >>> 9);
    b = (c + (c << 3)) | 0;
    c = (((c << 21) | (c >>> 11)) + sum) | 0;
    return (sum >>> 0) / 2 ** 32;
  }

  const between = (low, high) => low + Math.floor(next() * (high - low + 1));

  function shuffled(list) {
    const items = list.slice();
    for (let index = items.length - 1; index > 0; index -= 1) {
      const other = between(0, index);
      [items[index], items[other]] = [items[other], items[index]];
    }
    return items;
  }

  function weighted(entries) {
    let left = next() * entries.reduce((sum, entry) => sum + entry.weight, 0);
    return entries.find((entry) => (left -= entry.weight) < 0) || entries.at(-1);
  }

  for (let round = 0; round < WARM_UP; round += 1) next();

  return {
    next,
    between,
    shuffled,
    weighted,
    pick: (list) => list[between(0, list.length - 1)],
    normal: () => Math.sqrt(-2 * Math.log(1 - next())) * Math.cos(2 * Math.PI * next()),
  };
}

module.exports = { createRandom };

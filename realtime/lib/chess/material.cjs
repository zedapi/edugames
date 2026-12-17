"use strict";

function inventory(board, color) {
  const items = { p: 0, n: 0, b: 0, r: 0, q: 0, lightBishops: 0, darkBishops: 0 };
  for (let rank = 0; rank < 8; rank += 1) {
    for (let file = 0; file < 8; file += 1) {
      const piece = board[rank][file];
      if (!piece || piece.color !== color || piece.type === "k") continue;
      items[piece.type] += 1;
      if (piece.type === "b") {
        if ((rank + file) % 2 === 0) items.lightBishops += 1;
        else items.darkBishops += 1;
      }
    }
  }
  return items;
}

function canMate(board, color) {
  const other = color === "white" ? "black" : "white";
  const mine = inventory(board, color === "white" ? "w" : "b");
  const theirs = inventory(board, other === "white" ? "w" : "b");

  if (mine.p > 0 || mine.r > 0 || mine.q > 0) return true;

  const bishops = mine.lightBishops + mine.darkBishops;
  if (mine.n === 0 && bishops === 0) return false;
  if (mine.n >= 2 || (mine.n >= 1 && bishops >= 1)) return true;
  if (mine.n === 1) return theirs.p + theirs.n + theirs.b + theirs.r > 0;
  if (mine.lightBishops > 0 && mine.darkBishops > 0) return true;

  const otherColourBishops = mine.lightBishops > 0 ? theirs.darkBishops : theirs.lightBishops;
  return theirs.p + theirs.n + otherColourBishops > 0;
}

module.exports = { canMate, inventory };

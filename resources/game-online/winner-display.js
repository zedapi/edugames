export function resolveDisplayedWinner(serverWinner, hostScore, guestScore, finishReason) {
  var winner = String(serverWinner || "");
  if (winner === "host" || winner === "guest" || winner === "draw") {
    return winner;
  }
  if (finishReason === "unfinished") return "";

  var host = Number(hostScore || 0);
  var guest = Number(guestScore || 0);
  if (host === guest) return "draw";
  return host > guest ? "host" : "guest";
}

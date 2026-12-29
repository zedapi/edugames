export function takeBroadcastOrder() {
  const order = window.__LIVE_BROADCAST__;
  Reflect.deleteProperty(window, "__LIVE_BROADCAST__");

  if (order?.version !== 2 || typeof order.ticket !== "string" || order.ticket === "") {
    return null;
  }

  return { ticket: order.ticket, caption: order.caption, sound: order.sound };
}

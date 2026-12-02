"use strict";

const DEFAULT_TRUSTED_PROXY_HOPS = 1;
const MAX_TRUSTED_PROXY_HOPS = 10;

function normalizeAddress(value) {
  const text = String(value == null ? "" : value).trim();
  if (!text) return "";
  if (text.length > 60) return "";

  const unbracketed = text.startsWith("[") && text.includes("]")
    ? text.slice(1, text.indexOf("]"))
    : text;

  const withoutPort =
    unbracketed.indexOf(":") === unbracketed.lastIndexOf(":") && unbracketed.includes(".")
      ? unbracketed.split(":")[0]
      : unbracketed;

  const candidate = withoutPort.replace(/^::ffff:/i, "");

  return /^[0-9a-fA-F.:]+$/.test(candidate) ? candidate : "";
}

function resolveTrustedProxyHops(value) {
  const parsed = parseInt(String(value == null ? "" : value), 10);
  if (!Number.isFinite(parsed) || parsed < 0) return DEFAULT_TRUSTED_PROXY_HOPS;

  return Math.min(parsed, MAX_TRUSTED_PROXY_HOPS);
}

// Rate limiting must key on an address the client cannot choose. `X-Forwarded-For`
// grows left-to-right, so only the last `trustedProxyHops` entries were written by
// infrastructure we control; everything to their left is attacker-supplied.
// `trustedProxyHops: 0` means the socket is exposed directly and no header is trusted.
function clientIpFromHandshake(handshake, trustedProxyHops) {
  const safe = handshake && typeof handshake === "object" ? handshake : {};
  const headers = safe.headers && typeof safe.headers === "object" ? safe.headers : {};
  const hops = resolveTrustedProxyHops(trustedProxyHops);
  const direct = normalizeAddress(safe.address);

  if (hops <= 0) return direct;

  const rawForwarded = headers["x-forwarded-for"];
  const forwarded = (Array.isArray(rawForwarded) ? rawForwarded.join(",") : String(rawForwarded || ""))
    .split(",")
    .map(normalizeAddress)
    .filter(Boolean);

  if (forwarded.length > 0) {
    const index = Math.max(0, forwarded.length - hops);

    return forwarded[index];
  }

  if (hops === 1) {
    const realIp = normalizeAddress(headers["x-real-ip"]);
    if (realIp) return realIp;
  }

  return direct;
}

module.exports = {
  DEFAULT_TRUSTED_PROXY_HOPS,
  MAX_TRUSTED_PROXY_HOPS,
  clientIpFromHandshake,
  normalizeAddress,
  resolveTrustedProxyHops,
};

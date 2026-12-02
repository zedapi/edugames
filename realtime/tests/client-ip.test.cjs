"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const {
  DEFAULT_TRUSTED_PROXY_HOPS,
  clientIpFromHandshake,
  normalizeAddress,
  resolveTrustedProxyHops,
} = require("../lib/client-ip.cjs");

function handshake(xff, address) {
  return {
    address: address == null ? "10.0.0.9" : address,
    headers: xff == null ? {} : { "x-forwarded-for": xff },
  };
}

test("a spoofed left-most forwarded value never changes the limiter key", () => {
  const real = clientIpFromHandshake(handshake("203.0.113.7"), 1);

  assert.equal(real, "203.0.113.7");
  assert.equal(clientIpFromHandshake(handshake("1.1.1.1, 203.0.113.7"), 1), real);
  assert.equal(clientIpFromHandshake(handshake("2.2.2.2, 203.0.113.7"), 1), real);
  assert.equal(
    clientIpFromHandshake(handshake("9.9.9.9, 8.8.8.8, 203.0.113.7"), 1),
    real,
  );
});

test("more trusted hops peel further left but never past the chain start", () => {
  const chain = "1.1.1.1, 203.0.113.7, 198.51.100.4";

  assert.equal(clientIpFromHandshake(handshake(chain), 1), "198.51.100.4");
  assert.equal(clientIpFromHandshake(handshake(chain), 2), "203.0.113.7");
  assert.equal(clientIpFromHandshake(handshake(chain), 3), "1.1.1.1");
  assert.equal(clientIpFromHandshake(handshake(chain), 9), "1.1.1.1");
});

test("zero trusted hops ignores forwarding headers entirely", () => {
  assert.equal(
    clientIpFromHandshake(handshake("203.0.113.7", "10.0.0.9"), 0),
    "10.0.0.9",
  );
  assert.equal(
    clientIpFromHandshake(
      { address: "10.0.0.9", headers: { "x-real-ip": "203.0.113.7" } },
      0,
    ),
    "10.0.0.9",
  );
});

test("x-real-ip is only honoured for a single trusted hop and without a forwarded chain", () => {
  const withRealIp = { address: "10.0.0.9", headers: { "x-real-ip": "203.0.113.7" } };

  assert.equal(clientIpFromHandshake(withRealIp, 1), "203.0.113.7");
  assert.equal(clientIpFromHandshake(withRealIp, 2), "10.0.0.9");
});

test("malformed forwarded entries are discarded rather than trusted", () => {
  assert.equal(
    clientIpFromHandshake(handshake("not an ip, 203.0.113.7"), 1),
    "203.0.113.7",
  );
  assert.equal(clientIpFromHandshake(handshake("<script>, junk"), 1), "10.0.0.9");
  assert.equal(clientIpFromHandshake(handshake(""), 1), "10.0.0.9");
  assert.equal(clientIpFromHandshake(null, 1), "");
});

test("addresses are normalized to a stable limiter key", () => {
  assert.equal(normalizeAddress("::ffff:203.0.113.7"), "203.0.113.7");
  assert.equal(normalizeAddress("203.0.113.7:51515"), "203.0.113.7");
  assert.equal(normalizeAddress("[2001:db8::1]:443"), "2001:db8::1");
  assert.equal(normalizeAddress("  10.0.0.9  "), "10.0.0.9");
  assert.equal(normalizeAddress("bad;value"), "");
});

test("hop configuration is clamped and falls back to the documented default", () => {
  assert.equal(resolveTrustedProxyHops(undefined), DEFAULT_TRUSTED_PROXY_HOPS);
  assert.equal(resolveTrustedProxyHops("abc"), DEFAULT_TRUSTED_PROXY_HOPS);
  assert.equal(resolveTrustedProxyHops(-3), DEFAULT_TRUSTED_PROXY_HOPS);
  assert.equal(resolveTrustedProxyHops("0"), 0);
  assert.equal(resolveTrustedProxyHops("2"), 2);
  assert.equal(resolveTrustedProxyHops(999), 10);
});

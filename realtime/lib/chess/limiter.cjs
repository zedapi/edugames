"use strict";

function createLimiter() {
  const buckets = new Map();
  const windows = new Map();

  function hit(key, max, windowMs, now) {
    let bucket = buckets.get(key);
    if (!bucket || bucket.resetAt <= now) {
      bucket = { count: 0, resetAt: now + windowMs };
      buckets.set(key, bucket);
    }
    bucket.count += 1;
    return bucket.count > max;
  }

  function recent(key, windowMs, now) {
    const times = windows.get(key);
    if (!times) return 0;
    while (times.length > 0 && times[0] <= now - windowMs) times.shift();
    if (times.length === 0) windows.delete(key);
    return times.length;
  }

  function record(key, now) {
    const times = windows.get(key) || [];
    times.push(now);
    windows.set(key, times);
  }

  function sweep(now) {
    for (const [key, times] of windows) {
      if (times[times.length - 1] <= now - 120000) windows.delete(key);
    }
    for (const [key, bucket] of buckets) {
      if (bucket.resetAt <= now) buckets.delete(key);
    }
  }

  return { hit, recent, record, sweep, size: () => buckets.size };
}

module.exports = { createLimiter };

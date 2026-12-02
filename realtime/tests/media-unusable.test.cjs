"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const {
  UNUSABLE_REASONS,
  BLOCKED_SCAN_STATUSES,
  CLEAN_SCAN_STATUSES,
  UNUSABLE_STATUSES,
  mediaAssetIsUnusable,
} = require("../lib/media-unusable.cjs");

const cdn = (state) => ({ cdn: state });

test("a local asset is never judged by the CDN rule", () => {
  assert.equal(mediaAssetIsUnusable("public", cdn({ status: "failed" })), false);
  assert.equal(mediaAssetIsUnusable("", cdn({ status: "failed" })), false);
});

test("a blocked, infected, undecodable or deleted reason is unusable", () => {
  for (const reason of UNUSABLE_REASONS) {
    assert.equal(
      mediaAssetIsUnusable("cdn", cdn({ status: "failed", unavailable_reason: reason })),
      true,
      reason,
    );
  }
});

test("a failed or quarantined status is unusable even with no reason", () => {
  for (const status of UNUSABLE_STATUSES) {
    assert.equal(mediaAssetIsUnusable("cdn", cdn({ status })), true, status);
  }
});

test("an infected scan is unusable even while the status still reads processing", () => {
  assert.equal(
    mediaAssetIsUnusable("cdn", cdn({ status: "processing", scan_status: "infected" })),
    true,
  );
});

test("a ready, clean asset is usable whatever reason an earlier block left behind", () => {
  for (const scan of CLEAN_SCAN_STATUSES) {
    assert.equal(
      mediaAssetIsUnusable("cdn", cdn({ status: "ready", scan_status: scan, unavailable_reason: "blocked" })),
      false,
      scan,
    );
  }
});

test("an unfinished upload is not yet unusable", () => {
  assert.equal(mediaAssetIsUnusable("cdn", cdn({ status: "processing", scan_status: "pending" })), false);
});

test("metadata arriving as a json string is read, and unreadable metadata is not guessed at", () => {
  assert.equal(
    mediaAssetIsUnusable("cdn", JSON.stringify(cdn({ status: "failed", unavailable_reason: "blocked" }))),
    true,
  );
  assert.equal(mediaAssetIsUnusable("cdn", "{not json"), false);
  assert.equal(mediaAssetIsUnusable("cdn", null), false);
  assert.equal(mediaAssetIsUnusable("cdn", {}), false);
});

test("the case the CDN reports is irrelevant", () => {
  assert.equal(mediaAssetIsUnusable("cdn", cdn({ status: " FAILED " })), true);
  assert.equal(
    mediaAssetIsUnusable("cdn", cdn({ status: "Ready", scan_status: "CLEAN", unavailable_reason: "BLOCKED" })),
    false,
  );
});

/**
 * The rule exists twice: here and in `app/Support/MediaAssetUrl.php`. A list that grows on one side
 * only would make the quiz disagree with every surface that serves the picture, so the two are
 * compared rather than trusted.
 */
test("every list matches the application's own constants", () => {
  const source = fs.readFileSync(
    path.join(__dirname, "..", "..", "app", "Support", "MediaAssetUrl.php"),
    "utf8",
  );

  const phpList = (name) => {
    const match = new RegExp(`const ${name} = \\[([^\\]]*)\\]`).exec(source);
    assert.ok(match, `${name} not found in MediaAssetUrl.php`);

    return match[1]
      .split(",")
      .map((entry) => entry.trim().replace(/^'|'$/g, ""))
      .filter(Boolean);
  };

  assert.deepEqual(UNUSABLE_REASONS, phpList("UNUSABLE_REASONS"));
  assert.deepEqual(BLOCKED_SCAN_STATUSES, phpList("BLOCKED_SCAN_STATUSES"));
  assert.deepEqual(CLEAN_SCAN_STATUSES, phpList("CLEAN_SCAN_STATUSES"));

  const phpMap = (name) => {
    const match = new RegExp(`const ${name} = \\[([^\\]]*)\\]`).exec(source);
    assert.ok(match, `${name} not found in MediaAssetUrl.php`);

    return Object.fromEntries(
      match[1]
        .split(",")
        .map((entry) => entry.split("=>").map((part) => part.trim().replace(/^'|'$/g, "")))
        .filter((pair) => pair.length === 2 && pair[0] !== "")
        .map(([key, value]) => [key, value]),
    );
  };

  // Keys and values both: the relay only needs the keys, but swapping the reasons would hand a
  // quarantined object the undecodable sentence and the other way round.
  const statuses = phpMap("UNUSABLE_STATUSES");

  assert.deepEqual(statuses, { quarantined: "infected", failed: "encode_failed" });
  assert.deepEqual([...UNUSABLE_STATUSES].sort(), Object.keys(statuses).sort());

  for (const reason of Object.values(statuses)) {
    assert.ok(UNUSABLE_REASONS.includes(reason), `${reason} is not an unusable reason`);
  }
});

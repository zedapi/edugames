"use strict";

// Mirrors `app/Support/MediaAssetUrl.php`. The relay reads `media_assets.metadata` itself, so the
// rule exists twice; `realtime/tests/media-unusable.test.cjs` reads the PHP constants and fails if
// the two drift apart.
const UNUSABLE_REASONS = ["blocked", "infected", "encode_failed", "deleted"];
const BLOCKED_SCAN_STATUSES = ["infected", "malicious", "quarantined", "failed", "error"];
const CLEAN_SCAN_STATUSES = ["clean", "passed", "ready", "completed"];
const UNUSABLE_STATUSES = ["failed", "quarantined"];

function normalize(value) {
  return String(value || "").trim().toLowerCase();
}

/**
 * A CDN-backed row whose object the CDN will never serve. The question keeps its answer and the
 * player is told the picture is missing rather than seeing it silently vanish.
 */
function mediaAssetIsUnusable(disk, rawMetadata) {
  if (String(disk || "") !== "cdn") return false;

  let metadata = rawMetadata;
  if (typeof metadata === "string") {
    try {
      metadata = JSON.parse(metadata);
    } catch (error) {
      return false;
    }
  }

  const cdn = metadata && typeof metadata === "object" ? metadata.cdn : null;
  if (!cdn || typeof cdn !== "object") return false;

  const status = normalize(cdn.status);
  const scanStatus = normalize(cdn.scan_status);
  const reason = normalize(cdn.unavailable_reason);

  // The same clauses as `MediaAssetUrl::cdnTerminalUnusable()`, in the same order: a ready, clean
  // asset is never unusable, whatever reason an earlier block left behind.
  if (status === "ready" && CLEAN_SCAN_STATUSES.includes(scanStatus)) return false;

  return (
    UNUSABLE_REASONS.includes(reason) ||
    BLOCKED_SCAN_STATUSES.includes(scanStatus) ||
    UNUSABLE_STATUSES.includes(status)
  );
}

module.exports = {
  UNUSABLE_REASONS,
  BLOCKED_SCAN_STATUSES,
  CLEAN_SCAN_STATUSES,
  UNUSABLE_STATUSES,
  mediaAssetIsUnusable,
};

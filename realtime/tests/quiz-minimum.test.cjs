"use strict";

const assert = require("node:assert/strict");
const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const {
  DEFAULT_MIN_QUESTIONS,
  minQuestionsFromClaim,
  hasEnoughQuestions,
} = require("../lib/quiz-minimum.cjs");
const { playableOptions } = require("../lib/quiz-options.cjs");
const { parseSignedSocketToken } = require("../lib/socket-token.cjs");

const SECRET = "quiz-minimum-node-secret";

function signedQuizToken(extra) {
  const now = Math.floor(Date.now() / 1000);
  const payload = Object.assign(
    {
      uid: 7,
      uname: "teacher",
      role: "user",
      sid: "a".repeat(64),
      gid: "guest",
      iat: now,
      exp: now + 300,
      nonce: "0123456789abcdef",
      aud: "online-quiz",
      purpose: "socket-auth",
    },
    extra,
  );
  const part = Buffer.from(JSON.stringify(payload)).toString("base64url");
  return part + "." + crypto.createHmac("sha256", SECRET).update(part).digest("hex");
}

function claimOf(token) {
  const payload = parseSignedSocketToken(token, {
    secret: SECRET,
    audience: "online-quiz",
    purpose: "socket-auth",
    maxTtlSeconds: 300,
  });
  assert.ok(payload, "the signed token is accepted");
  return minQuestionsFromClaim(payload.min_questions);
}

test("the fallback minimum is five", () => {
  assert.equal(DEFAULT_MIN_QUESTIONS, 5);
});

test("a token without the minimum claim fails closed to five", () => {
  assert.equal(claimOf(signedQuizToken({})), 5);
});

test("a signed minimum claim is used as sent", () => {
  assert.equal(claimOf(signedQuizToken({ min_questions: 5 })), 5);
  assert.equal(claimOf(signedQuizToken({ min_questions: 8 })), 8);
  assert.equal(claimOf(signedQuizToken({ min_questions: 1 })), 1);
});

test("a missing, zero, negative, fractional or non-numeric claim fails closed to five", () => {
  for (const value of [undefined, null, "", 0, "0", -2, "-2", 1.5, "abc", true, {}]) {
    assert.equal(minQuestionsFromClaim(value), 5, JSON.stringify(value));
  }
});

test("a subject is ready only at the minimum of playable questions", () => {
  assert.equal(hasEnoughQuestions(4, 5), false);
  assert.equal(hasEnoughQuestions(5, 5), true);
  assert.equal(hasEnoughQuestions(6, 5), true);
  assert.equal(hasEnoughQuestions(7, 8), false);
  assert.equal(hasEnoughQuestions(4, undefined), false);
  assert.equal(hasEnoughQuestions(5, undefined), true);
  assert.equal(hasEnoughQuestions(3, 0), false);
});

test("enough raw rows with too few playable questions is refused", () => {
  const rows = [
    ["4", "5", "", "", 0],
    ["4", "5", "", "", 1],
    ["4", "5", "6", "", 2],
    ["4", "5", "", "", 2],
    ["4", "", "", "", 0],
  ];
  const playable = rows.filter((row) => playableOptions(row.slice(0, 4), row[4]) !== null);

  assert.equal(rows.length, 5);
  assert.equal(playable.length, 3);
  assert.equal(hasEnoughQuestions(playable.length, 5), false);
  assert.equal(hasEnoughQuestions(rows.length, 5), true);
});

test("the quiz server takes the minimum from the token and checks it on playable questions only", () => {
  const source = fs.readFileSync(path.resolve(__dirname, "../online-quiz-server.cjs"), "utf8");

  assert.match(source, /minQuestions: minQuestionsFromClaim\(payload\.min_questions\),/);
  assert.match(source, /session\.minQuestions = next\.minQuestions;/);
  assert.match(
    source,
    /subjectData = await loadSubjectAndQuestions\(uid, subjectId, session\.minQuestions\);/,
  );
  assert.match(
    source,
    /\.filter\(Boolean\);\s*if \(!hasEnoughQuestions\(questions\.length, minQuestions\)\) return null;/,
  );
  assert.doesNotMatch(source, /raw\.length </);
  assert.doesNotMatch(source, /questions\.length < \d/);
  assert.doesNotMatch(source, /minimum \d+ ta/);
});

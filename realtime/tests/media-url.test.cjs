"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { buildMediaImageUrl } = require("../lib/media-url.cjs");

const uuid = "0b9f1c2e-3d4a-4b5c-8d6e-7f8091a2b3c4";

test("an interface locale prefixes the image route", () => {
  for (const locale of ["uz", "ru", "en", "de", "es"]) {
    assert.equal(buildMediaImageUrl(locale, uuid), `/${locale}/images/${uuid}`);
  }
});

test("a content language with no interface route falls back to the site default", () => {
  assert.equal(buildMediaImageUrl("kk", uuid), `/uz/images/${uuid}`);
  assert.equal(buildMediaImageUrl("fr", uuid), `/uz/images/${uuid}`);
  assert.equal(buildMediaImageUrl("", uuid), `/uz/images/${uuid}`);
});

test("a missing media uuid yields no url", () => {
  assert.equal(buildMediaImageUrl("uz", ""), "");
});

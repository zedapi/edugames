"use strict";

const ROUTE_LOCALES = ["uz", "ru", "en", "de", "es"];
const DEFAULT_ROUTE_LOCALE = "uz";

function routeLocale(locale) {
  const safeLocale = String(locale || "").trim().toLowerCase();
  return ROUTE_LOCALES.includes(safeLocale) ? safeLocale : DEFAULT_ROUTE_LOCALE;
}

function buildMediaImageUrl(locale, mediaUuid, grant) {
  const safeUuid = String(mediaUuid || "").trim();
  if (!safeUuid) return "";
  const url = "/" + routeLocale(locale) + "/images/" + encodeURIComponent(safeUuid);
  const safeGrant = String(grant || "").trim();
  return safeGrant ? url + "?g=" + encodeURIComponent(safeGrant) : url;
}

module.exports = { buildMediaImageUrl, routeLocale, ROUTE_LOCALES, DEFAULT_ROUTE_LOCALE };

/**
 * Locale links are rendered with the query the request arrived with. A tab that
 * rewrites the query client-side would otherwise switch locale back into the
 * panel the visitor just left, so the live query always wins.
 */
export function localeHrefWithSearch(href, search, origin) {
    if (typeof href !== 'string' || href === '') {
        return href;
    }

    try {
        const url = new URL(href, origin);
        url.search = typeof search === 'string' ? search : '';

        return url.toString();
    } catch {
        return href;
    }
}

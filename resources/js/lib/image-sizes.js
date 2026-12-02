export const TRUE_FALSE_HEIGHT_CAPS = [
    { maxViewport: 480, height: 200 },
    { maxViewport: 640, height: 220 },
    { maxViewport: null, height: 280 },
];

export function heightCappedSizes(width, height, caps, viewportShare = 92) {
    const naturalWidth = Number(width);
    const naturalHeight = Number(height);

    if (!(naturalWidth > 0) || !(naturalHeight > 0)) {
        return '';
    }

    const aspect = naturalWidth / naturalHeight;

    return caps
        .map(({ maxViewport, height: capHeight }) => {
            const slot = Math.max(1, Math.round(Math.min(capHeight * aspect, naturalWidth)));
            const size = `min(${viewportShare}vw, ${slot}px)`;

            return maxViewport === null ? size : `(max-width: ${maxViewport}px) ${size}`;
        })
        .join(', ');
}

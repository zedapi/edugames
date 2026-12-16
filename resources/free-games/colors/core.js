export function getGridSize(lvl) {
    return Math.min(Math.floor(lvl / 2) + 2, 9);
}

export function rand(min, max) {
    return Math.floor(Math.random() * (max - min + 1)) + min;
}

export function srgbToLinear(v) {
    const srgb = v / 255;
    if (srgb <= 0.04045) return srgb / 12.92;
    return Math.pow((srgb + 0.055) / 1.055, 2.4);
}

export function relativeLuminance(rgb) {
    const r = srgbToLinear(rgb.r);
    const g = srgbToLinear(rgb.g);
    const b = srgbToLinear(rgb.b);
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrastRatio(a, b) {
    const l1 = relativeLuminance(a);
    const l2 = relativeLuminance(b);
    const lighter = Math.max(l1, l2);
    const darker = Math.min(l1, l2);
    return (lighter + 0.05) / (darker + 0.05);
}

export function buildColors(level) {
    let r = rand(0, 200);
    let g = rand(0, 200);
    let b = rand(0, 200);
    let diff = Math.max(45 - (level * 2), 4);

    let tr = Math.min(r + diff, 255);
    let tg = Math.min(g + diff, 255);
    let tb = Math.min(b + diff, 255);

    const minRatio = Math.max(1.12, 1.28 - level * 0.01);
    let tries = 0;
    while (tries < 8 && contrastRatio({ r, g, b }, { r: tr, g: tg, b: tb }) < minRatio) {
        diff = Math.min(diff + 4, 80);
        tr = Math.min(r + diff, 255);
        tg = Math.min(g + diff, 255);
        tb = Math.min(b + diff, 255);
        tries += 1;
    }

    if (contrastRatio({ r, g, b }, { r: tr, g: tg, b: tb }) < minRatio) {
        r = rand(0, 200);
        g = rand(0, 200);
        b = rand(0, 200);
        diff = Math.max(45 - (level * 2), 4);
        tr = Math.min(r + diff, 255);
        tg = Math.min(g + diff, 255);
        tb = Math.min(b + diff, 255);
    }

    return {
        base: `rgb(${r}, ${g}, ${b})`,
        odd: `rgb(${tr}, ${tg}, ${tb})`
    };
}

export const MIN_TILE_PX = 40;

export function fitGridSide(level, previousSide, boxPx, { inset = 0, gap = 0, floor = MIN_TILE_PX } = {}) {
    const wanted = getGridSize(level);
    const tile = (side) => (boxPx - inset - (side - 1) * gap) / side;

    if (!(boxPx > 0) || tile(wanted) >= floor) return wanted;

    const ceiling = Math.max(2, Math.floor((boxPx - inset + gap) / (floor + gap)));

    return Math.min(previousSide > 0 ? previousSide : wanted, ceiling);
}

function comparePanels(a, b) {
    if (a.score !== b.score) return b.score - a.score;
    if (a.level !== b.level) return b.level - a.level;
    return a.wrongTaps - b.wrongTaps;
}

export function rankPanels(panels) {
    const sorted = [...panels].sort(comparePanels);
    let place = 0;
    const ranked = sorted.map((panel, index) => {
        if (index === 0 || comparePanels(sorted[index - 1], panel) !== 0) place = index + 1;
        return { panel, place };
    });
    const winners = ranked.filter((entry) => entry.place === 1).map((entry) => entry.panel);

    return { ranked, winners, draw: winners.length > 1 };
}

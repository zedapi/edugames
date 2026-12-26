export const CARD_FLOOR_PX = 40;
export const PANEL_HEAD_PX = 44;
export const PANEL_TILE_GAP_PX = 4;

const GAP_PX = 6;
const EDGE_PX = 8;
const PANEL_PAD_PX = 4;
const CORNER_WIDTH_PX = 72;
const CORNER_HEIGHT_PX = 60;
const ROW_WIDTH_PX = 1024;

function columnsFor(count, width, height) {
    if (count < 2) return 1;
    if (count === 4) return width >= ROW_WIDTH_PX ? 4 : 2;
    if (count === 3) return width >= ROW_WIDTH_PX || width > height ? 3 : 1;

    return width > height ? 2 : 1;
}

export function panelLayout({ count, width, height, low = false }) {
    const columns = columnsFor(count, width, height);
    const rows = Math.ceil(count / columns);
    const strip = low ? 0 : Math.min(64, Math.max(40, Math.round(height * 0.065)));
    const left = low ? CORNER_WIDTH_PX : EDGE_PX;
    const top = low ? EDGE_PX / 2 : EDGE_PX / 2 + strip + GAP_PX;
    const bottom = low ? EDGE_PX / 2 : CORNER_HEIGHT_PX;
    const panelWidth = (width - left - EDGE_PX - (columns - 1) * GAP_PX) / columns;
    const panelHeight = (height - top - bottom - (rows - 1) * GAP_PX) / rows;
    const side = Math.floor(Math.max(0, Math.min(panelWidth - 2 * PANEL_PAD_PX, panelHeight - PANEL_HEAD_PX - PANEL_PAD_PX)));

    return { columns, rows, strip, left, top, bottom, gap: GAP_PX, edge: EDGE_PX, pad: PANEL_PAD_PX, side };
}

export function cardSide(side) {
    return (side - 3 * PANEL_TILE_GAP_PX) / 4;
}

export function cardsFit(layout) {
    return cardSide(layout.side) >= CARD_FLOOR_PX;
}

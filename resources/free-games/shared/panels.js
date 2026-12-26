import { LOW_STAGE } from './stage.js';

export const CARD_FLOOR_PX = 40;
export const PANEL_HEAD_PX = 44;
export const PANEL_TILE_GAP_PX = 4;
export const PLAYER_COUNTS = [2, 3, 4];

const GAP_PX = 6;
const EDGE_PX = 8;
const PANEL_PAD_PX = 4;
const PANEL_BAR_PX = 8;
const PANEL_WIDTH_PX = 440;
const CORNER_WIDTH_PX = 72;
const CORNER_HEIGHT_PX = 60;
const CORNER_EDGE_PX = 12;
const ROW_WIDTH_PX = 1024;
const SMALL_WIDTH_PX = 640;
const SMALL_HEIGHT_PX = 480;
const SMALL_COUNT = 2;

function layoutOf(columns, { count, width, height, low = false }) {
    const rows = Math.ceil(count / columns);
    const strip = low ? 0 : Math.min(64, Math.max(40, Math.round(height * 0.065)));
    const left = low ? CORNER_WIDTH_PX : EDGE_PX;
    const top = low ? EDGE_PX / 2 : EDGE_PX / 2 + strip + GAP_PX;
    const bottom = low ? EDGE_PX / 2 : CORNER_HEIGHT_PX;
    const columnWidth = (width - left - EDGE_PX - (columns - 1) * GAP_PX) / columns;
    const rowHeight = (height - top - bottom - (rows - 1) * GAP_PX) / rows;
    const side = Math.floor(Math.max(0, Math.min(columnWidth - 2 * PANEL_PAD_PX, rowHeight - PANEL_HEAD_PX - PANEL_BAR_PX - PANEL_PAD_PX)));
    const panel = Math.floor(Math.min(columnWidth, Math.max(side + 2 * PANEL_PAD_PX, PANEL_WIDTH_PX)));

    return { columns, rows, strip, left, top, bottom, gap: GAP_PX, edge: EDGE_PX, pad: PANEL_PAD_PX, side, panel };
}

export function panelLayout(room) {
    const { count, width } = room;
    if (count === 4) return layoutOf(width >= ROW_WIDTH_PX ? 4 : 2, room);

    return Array.from({ length: count }, (_, index) => layoutOf(count - index, room))
        .reduce((best, next) => (next.side > best.side ? next : best));
}

export function cardSide(side) {
    return (side - 3 * PANEL_TILE_GAP_PX) / 4;
}

export function cardsFit(layout) {
    return cardSide(layout.side) >= CARD_FLOOR_PX;
}

export function measureRoom(node) {
    const style = window.getComputedStyle(node);
    const inset = (side) => Number.parseFloat(style.getPropertyValue(`--room-${side}`)) || 0;

    return {
        width: node.clientWidth - inset('left') - inset('right'),
        height: node.clientHeight - Math.max(0, inset('bottom') - CORNER_EDGE_PX),
        low: window.matchMedia(LOW_STAGE).matches,
        small: window.innerWidth < SMALL_WIDTH_PX || window.innerHeight < SMALL_HEIGHT_PX,
    };
}

export function playersFit(count, room) {
    return (count <= SMALL_COUNT || ! room.small) && cardsFit(panelLayout({ count, ...room }));
}

export function offeredCounts(room) {
    return PLAYER_COUNTS.filter((count) => playersFit(count, room));
}

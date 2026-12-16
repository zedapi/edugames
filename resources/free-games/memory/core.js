export const GAME_TIME_SECONDS = 30;
export const PREP_TIME_SECONDS = 10;

export function sequenceLength(level) {
    return level + 3;
}

export function buildSequence(level) {
    const count = sequenceLength(level);
    const positions = Array.from({ length: 16 }, (_, i) => i).sort(() => Math.random() - 0.5);
    return positions.slice(0, count);
}

export const MP_CORRECT_POINTS = 5;
export const MP_MAX_LEVEL = 10;
export const MIN_CARD_PX = 40;
export const MP_BOARD_INSET = 12;
export const MP_BOARD_GAP = 4;

const MP_STAGE_GAP = 10;
const MP_PANEL_CHROME_X = 18;
const MP_PANEL_CHROME_Y = 52;
const MP_CONTROLS_RESERVE = 64;

export function nextPanelLevel(level) {
    return Math.min(level + 1, MP_MAX_LEVEL);
}

export function cardPx(boardPx, inset = MP_BOARD_INSET, gap = MP_BOARD_GAP) {
    return (boardPx - inset - 3 * gap) / 4;
}

function topbarPx(width) {
    if (width >= 1280) return 68;
    return width >= 640 ? 64 : 56;
}

function columnsFor(count, width) {
    if (count === 3) return width >= 1024 ? 3 : 1;
    return width >= 640 && count > 1 ? 2 : 1;
}

export function panelBoardPx(count, width, height) {
    const columns = columnsFor(count, width);
    const rows = Math.ceil(count / columns);
    const sidePad = Math.min(20, Math.max(10, width * 0.018));
    const topPad = Math.min(22, Math.max(10, height * 0.02));
    const stageWidth = width - 2 * sidePad;
    const stageHeight = height - topbarPx(width) - topPad - MP_CONTROLS_RESERVE;
    const panelWidth = (stageWidth - (columns - 1) * MP_STAGE_GAP) / columns;
    const panelHeight = (stageHeight - (rows - 1) * MP_STAGE_GAP) / rows;

    return Math.max(0, Math.min(panelWidth - MP_PANEL_CHROME_X, panelHeight - MP_PANEL_CHROME_Y));
}

export function fitsPlayers(count, width, height) {
    if (count <= 1) return true;

    return cardPx(panelBoardPx(count, width, height)) >= MIN_CARD_PX;
}

export function clampPlayers(count, width, height) {
    for (let next = count; next > 1; next -= 1) {
        if (fitsPlayers(next, width, height)) return next;
    }

    return 1;
}

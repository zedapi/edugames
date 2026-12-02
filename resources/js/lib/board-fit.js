export const BOARD_FIT_DEFAULTS = {
    minColumns: 2,
    maxColumns: 16,
    maxCardPx: 184,
    minCardPx: 64,
    minTextCardPx: 132,
    maxZoomPercent: 140,
    minZoomPercent: 80,
    zoomStepPercent: 10,
};

function orphanPenalty(cardCount, columns) {
    const remainder = cardCount % columns;

    return remainder === 0 ? 0 : (columns - remainder) / columns;
}

function aspectPenalty(columns, rows, availWidth, availHeight) {
    if (!(availWidth > 0) || !(availHeight > 0) || !(rows > 0)) {
        return 0;
    }

    return Math.abs((columns / rows) - (availWidth / availHeight));
}

export function resolveBoardFit(input) {
    const options = { ...BOARD_FIT_DEFAULTS, ...input };
    const cardCount = Math.max(1, Math.trunc(options.cardCount ?? 0));
    const availWidth = Math.max(0, Number(options.availWidth) || 0);
    const availHeight = Math.max(0, Number(options.availHeight) || 0);
    const gapX = Math.max(0, Number(options.gapX) || 0);
    const gapY = Math.max(0, Number(options.gapY) || 0);
    const cardRatio = Number(options.cardRatio) > 0 ? Number(options.cardRatio) : 1;
    const floor = Math.max(1, Number(options.minCardPx) || BOARD_FIT_DEFAULTS.minCardPx);
    // A column count whose cards cannot reach the floor without leaving the box sideways
    // buys nothing: the board would scroll on both axes, and a horizontal scroll loses
    // the row a player is holding in their head. Height may overflow; width may not.
    const columnsAtFloor = Math.floor((availWidth + gapX) / (floor + gapX));
    const highestColumns = Math.max(
        options.minColumns,
        Math.min(options.maxColumns, cardCount, columnsAtFloor > 0 ? columnsAtFloor : options.maxColumns),
    );

    let best = null;

    for (let columns = options.minColumns; columns <= highestColumns; columns += 1) {
        const rows = Math.ceil(cardCount / columns);
        const widthBudget = (availWidth - gapX * (columns - 1)) / columns;
        const heightBudget = ((availHeight - gapY * (rows - 1)) / rows) * cardRatio;
        const cardSize = Math.min(widthBudget, heightBudget, options.maxCardPx);

        if (!(cardSize > 0)) {
            continue;
        }

        const score = cardSize
            - orphanPenalty(cardCount, columns) * (options.maxCardPx / 12)
            - aspectPenalty(columns, rows, availWidth, availHeight);

        if (best === null || score > best.score) {
            best = { columns, rows, cardSize, score };
        }
    }

    if (best === null) {
            const columns = Math.max(options.minColumns, highestColumns);
        best = { columns, rows: Math.ceil(cardCount / columns), cardSize: floor, score: 0 };
    }

    const cardSize = Math.max(best.cardSize, floor);
    const boardWidth = cardSize * best.columns + gapX * (best.columns - 1);
    const boardHeight = (cardSize / cardRatio) * best.rows + gapY * (best.rows - 1);
    const fits = boardWidth <= availWidth + 0.5 && boardHeight <= availHeight + 0.5;

    // The ceiling is the leftover fit headroom on both axes, floored to a whole zoom
    // step: a press of + can then never push the board past the box it was fitted to.
    const headroom = Math.min(
        boardWidth > 0 ? availWidth / boardWidth : 1,
        boardHeight > 0 ? availHeight / boardHeight : 1,
    );
    const headroomPercent = Math.floor((headroom * 100) / options.zoomStepPercent) * options.zoomStepPercent;
    const maxZoomPercent = fits
        ? Math.min(options.maxZoomPercent, Math.max(100, Number.isFinite(headroomPercent) ? headroomPercent : 100))
        : 100;

    return {
        columns: best.columns,
        rows: best.rows,
        cardSize,
        boardWidth,
        boardHeight,
        maxZoomPercent,
        fits,
    };
}

// The stored preference is kept whole and clamped per fit, so a reader who chose 130 %
// keeps it on the screen that can show it.
export function resolveZoomState(input) {
    const options = { ...BOARD_FIT_DEFAULTS, ...input };
    const ceiling = Math.max(100, Number(options.maxZoomPercent) || 100);
    const floor = options.scalable === false ? ceiling : Math.min(ceiling, options.minZoomPercent);
    const preference = Number.isFinite(Number(options.preference)) ? Number(options.preference) : 100;
    const zoom = Math.min(ceiling, Math.max(floor, preference));

    return {
        zoom,
        floor,
        ceiling,
        canZoomIn: zoom < ceiling,
        canZoomOut: zoom > floor,
    };
}

export function resolveBoardGaps(boardStyle) {
    const rowGap = Number.parseFloat(boardStyle.rowGap || '0');
    const columnGap = Number.parseFloat(boardStyle.columnGap || '0');

    return {
        gapY: Number.isFinite(rowGap) ? rowGap : 0,
        gapX: Number.isFinite(columnGap) ? columnGap : 0,
    };
}

export function resolveCardRatio(boardStyle) {
    const raw = (boardStyle.getPropertyValue('--mp-card-ratio') || '').trim();
    const [rawWidth, rawHeight = '1'] = raw.split('/');
    const width = Number.parseFloat(rawWidth);
    const height = Number.parseFloat(rawHeight);

    if (!(width > 0) || !(height > 0)) {
        return 1;
    }

    return width / height;
}

export function measureBoardBox(shell, boardStyle, view = window) {
    const shellStyle = view.getComputedStyle(shell);
    const padX = Number.parseFloat(shellStyle.paddingLeft || '0')
        + Number.parseFloat(shellStyle.paddingRight || '0');
    const shellBox = shell.getBoundingClientRect();
    const viewportHeight = view.innerHeight || view.document.documentElement.clientHeight || 0;
    const { gapX, gapY } = resolveBoardGaps(boardStyle);
    // The top edge is taken in document space: the play bar is sticky, so a refit while
    // the page is scrolled would otherwise read the scroll offset as extra height.
    const documentTop = shellBox.top + (view.scrollY || 0)
        + Number.parseFloat(shellStyle.paddingTop || '0')
        + Number.parseFloat(shellStyle.borderTopWidth || '0');

    return {
        availWidth: Math.max(0, shell.clientWidth - padX),
        availHeight: Math.max(0, viewportHeight - documentTop - bottomInset(shell, view)),
        gapX,
        gapY,
        cardRatio: resolveCardRatio(boardStyle),
    };
}

// What sits under the board is measured, not named: every ancestor's bottom padding,
// border and margin up to the body. The view-control reserve rides in `.mp-shell`'s
// padding-bottom, so the walk catches it without parsing a custom property whose
// computed value is still an unresolved calc().
function bottomInset(shell, view) {
    let total = 0;
    let node = shell;

    while (node && node !== view.document.body && node !== view.document.documentElement) {
        const style = view.getComputedStyle(node);
        total += Number.parseFloat(style.paddingBottom || '0')
            + Number.parseFloat(style.borderBottomWidth || '0')
            + Number.parseFloat(style.marginBottom || '0');
        node = node.parentElement;
    }

    return Number.isFinite(total) ? total : 0;
}

export function isFlowRegime(boardStyle) {
    return (boardStyle.getPropertyValue('--mp-flow') || '').trim() === '1';
}

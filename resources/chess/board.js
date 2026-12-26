import {Chessboard, COLOR, INPUT_EVENT_TYPE, BORDER_TYPE, FEN} from 'cm-chessboard/src/Chessboard.js';
import {Markers} from 'cm-chessboard/src/extensions/markers/Markers.js';
import {Arrows} from 'cm-chessboard/src/extensions/arrows/Arrows.js';
import {Accessibility} from 'cm-chessboard/src/extensions/accessibility/Accessibility.js';
import {piecesTranslations} from 'cm-chessboard/src/extensions/accessibility/I18n.js';
import {PromotionDialog, PROMOTION_DIALOG_RESULT_TYPE} from 'cm-chessboard/src/extensions/promotion-dialog/PromotionDialog.js';

export const ASSETS_URL = '/assets/chess/board/';
export const START_FEN = FEN.start;

const MARKER = {
    selected: {class: 'marker-selected', slice: 'markerFrame'},
    dot: {class: 'marker-dot', slice: 'markerDot', position: 'above'},
    ring: {class: 'marker-ring', slice: 'markerBevel', position: 'above'},
    lastTint: {class: 'marker-last', slice: 'markerSquare'},
    lastEdge: {class: 'marker-last-edge', slice: 'markerFrame'},
    checkFill: {class: 'marker-check', slice: 'markerCircleFilled'},
    checkEdge: {class: 'marker-check-edge', slice: 'markerFrame'},
    hint: {class: 'marker-hint', slice: 'markerCircle'},
    danger: {class: 'marker-danger', slice: 'markerFrame'},
    star: {class: 'marker-star', slice: 'markerStar', position: 'above'},
};

const KIND_TYPES = {
    last: [MARKER.lastTint, MARKER.lastEdge],
    check: [MARKER.checkFill, MARKER.checkEdge],
    hint: [MARKER.hint],
    danger: [MARKER.danger],
    star: [MARKER.star],
};

const ARROW = {
    hint: {class: 'arrow-hint'},
    best: {class: 'arrow-best'},
    bad: {class: 'arrow-bad'},
};

const PIECE_KEYS = ['p', 'n', 'b', 'r', 'q', 'k'];
const ACCESSIBLE_KEYS = ['chessboard', 'move_from', 'move_to', 'move_canceled', 'empty_square', 'input_disabled', 'input_white_enabled', 'input_black_enabled'];

export function applyPieceNames(strings) {
    const names = piecesTranslations.en;
    const source = strings.pieces || {};
    PIECE_KEYS.forEach((key) => {
        if (source[key]) {
            names.pieces_long[key] = source[key];
        }
    });
    if (strings.colors) {
        names.colors_long.w = strings.colors.w;
        names.colors_long.b = strings.colors.b;
    }
}

function prefersReducedMotion() {
    return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function colorOf(piece) {
    return piece ? piece.charAt(0) : null;
}

export function createBoard(options) {
    const {
        element,
        orientation = 'white',
        fen = START_FEN,
        strings = {},
        onMove = () => true,
        onRefuse = () => {},
        onSelect = () => {},
        reducedMotion = prefersReducedMotion(),
    } = options;

    applyPieceNames(strings);

    const board = new Chessboard(element, {
        position: fen,
        orientation: orientation === 'black' ? COLOR.black : COLOR.white,
        assetsUrl: ASSETS_URL,
        style: {
            cssClass: 'edugames',
            showCoordinates: true,
            borderType: BORDER_TYPE.none,
            pieces: {file: 'pieces.svg', tileSize: 40},
            animationDuration: reducedMotion ? 0 : 220,
        },
        extensions: [
            {class: Markers, props: {autoMarkers: null, sprite: 'markers.svg'}},
            {class: Arrows, props: {sprite: 'arrows.svg', headSize: 2.6, offsetTo: 0.45}},
            {
                class: Accessibility,
                props: {
                    language: 'en',
                    keyboardMoveInput: true,
                    movePieceForm: false,
                    boardAsTable: false,
                    piecesAsList: false,
                    brailleNotationInAlt: false,
                },
            },
            {class: PromotionDialog, props: {language: 'en'}},
        ],
    });

    const accessibility = board.getExtension(Accessibility);
    const promotion = board.getExtension(PromotionDialog);

    if (strings.accessibility) {
        ACCESSIBLE_KEYS.forEach((key) => {
            if (strings.accessibility[key]) {
                accessibility.t[key] = strings.accessibility[key];
            }
        });
        board.view.svg.setAttribute('aria-label', accessibility.t.chessboard);
    }

    board.view.piecesLayer.after(board.view.coordinatesGroup);

    if (strings.promotion) {
        Object.assign(promotion.t, strings.promotion);
        const group = board.view.svg.querySelector('.promotion-dialog-group');
        if (group) {
            group.setAttribute('aria-label', promotion.t.choosePromotion);
        }
    }

    const live = document.createElement('div');
    live.className = 'chess-sr';
    live.setAttribute('aria-live', 'polite');
    live.setAttribute('aria-atomic', 'true');
    element.parentNode.insertBefore(live, element.nextSibling);

    let currentFen = fen;
    let movable = null;
    let locked = false;
    let inputOn = false;
    let selection = null;
    let destroyed = false;
    const marks = {};
    let lastSquares = [];

    function clearSelection() {
        board.removeMarkers(MARKER.selected);
        board.removeMarkers(MARKER.dot);
        board.removeMarkers(MARKER.ring);
        selection = null;
    }

    function drawSelection(square, targets) {
        clearSelection();
        board.addMarker(MARKER.selected, square);
        targets.forEach((target) => {
            board.addMarker(board.getPiece(target.to) || target.capture ? MARKER.ring : MARKER.dot, target.to);
        });
        selection = {from: square, targets};
    }

    function finish(from, to, promotionPiece, previousFen) {
        const accepted = onMove({from, to, promotion: promotionPiece || null});
        Promise.resolve(accepted).then((ok) => {
            if (destroyed) {
                return;
            }
            if (ok === false) {
                board.setPosition(previousFen, !reducedMotion);
            }
        });
    }

    function handler(event) {
        if (destroyed || !movable) {
            return false;
        }

        if (event.type === INPUT_EVENT_TYPE.moveInputStarted) {
            const piece = board.getPiece(event.squareFrom);
            if (colorOf(piece) !== movable.color.charAt(0)) {
                return false;
            }
            const targets = movable.targets(event.squareFrom);
            onSelect({square: event.squareFrom, piece, targets});
            if (targets.length === 0) {
                clearSelection();
                onRefuse({from: event.squareFrom, to: null});
                return false;
            }
            drawSelection(event.squareFrom, targets);
            return true;
        }

        if (event.type === INPUT_EVENT_TYPE.validateMoveInput) {
            const active = selection;
            clearSelection();
            if (!active || event.squareFrom !== active.from) {
                return false;
            }
            if (colorOf(board.getPiece(event.squareTo)) === movable.color.charAt(0)) {
                return false;
            }
            const target = active.targets.find((candidate) => candidate.to === event.squareTo);
            if (!target) {
                onRefuse({from: event.squareFrom, to: event.squareTo});
                return false;
            }
            const previousFen = currentFen;
            const from = event.squareFrom;
            const to = event.squareTo;
            if (target.promotion) {
                board.showPromotionDialog(to, movable.color === 'black' ? COLOR.black : COLOR.white, (result) => {
                    if (destroyed) {
                        return;
                    }
                    if (result.type === PROMOTION_DIALOG_RESULT_TYPE.pieceSelected) {
                        finish(from, to, result.piece.charAt(1), previousFen);
                    } else {
                        board.setPosition(currentFen, !reducedMotion);
                    }
                });
                return true;
            }
            setTimeout(() => finish(from, to, null, previousFen), 0);
            return true;
        }

        if (event.type === INPUT_EVENT_TYPE.moveInputCanceled) {
            clearSelection();
        }

        return true;
    }

    function applyInput() {
        const wanted = Boolean(movable && movable.color && !locked);
        if (wanted === inputOn) {
            return;
        }
        if (wanted) {
            board.enableMoveInput(handler, movable.color === 'black' ? COLOR.black : COLOR.white);
        } else {
            board.cancelMoveInput();
            board.disableMoveInput();
            clearSelection();
        }
        inputOn = wanted;
    }

    function resetInput() {
        if (inputOn) {
            board.cancelMoveInput();
            board.disableMoveInput();
            inputOn = false;
        }
        clearSelection();
        applyInput();
    }

    function onKeydown(event) {
        if (event.key === 'Escape') {
            clearSelection();
        }
    }

    board.view.svg.addEventListener('keydown', onKeydown);

    const api = {
        element,
        getFen: () => currentFen,
        getOrientation: () => (board.getOrientation() === COLOR.black ? 'black' : 'white'),
        focus: () => board.view.svg.focus(),
        setPosition(nextFen, animated = true) {
            currentFen = nextFen;
            clearSelection();
            return board.setPosition(nextFen, animated && !reducedMotion);
        },
        setOrientation(color) {
            return board.setOrientation(color === 'black' ? COLOR.black : COLOR.white, false);
        },
        setMovable(next) {
            movable = next && next.color ? next : null;
            resetInput();
        },
        lock(value) {
            locked = Boolean(value);
            applyInput();
        },
        cancelPromotion() {
            if (board.isPromotionDialogShown()) {
                promotion.contextMenu(new Event('cancel'));
            }
        },
        markLast(from, to) {
            lastSquares.forEach((square) => {
                board.removeMarkers(MARKER.lastTint, square);
                board.removeMarkers(MARKER.lastEdge, square);
            });
            lastSquares = from && to ? [from, to] : [];
            lastSquares.forEach((square) => {
                board.addMarker(MARKER.lastTint, square);
                board.addMarker(MARKER.lastEdge, square);
            });
        },
        markCheck(square) {
            api.mark('check', square ? [square] : []);
        },
        mark(kind, squares) {
            const types = KIND_TYPES[kind];
            (marks[kind] || []).forEach((square) => types.forEach((type) => board.removeMarkers(type, square)));
            marks[kind] = squares || [];
            marks[kind].forEach((square) => types.forEach((type) => board.addMarker(type, square)));
        },
        arrow(from, to, kind = 'hint') {
            board.addArrow(ARROW[kind] || ARROW.hint, from, to);
        },
        clearArrows() {
            board.removeArrows();
        },
        announce(text) {
            live.textContent = '';
            window.setTimeout(() => {
                if (!destroyed) {
                    live.textContent = text;
                }
            }, 40);
        },
        destroy() {
            destroyed = true;
            board.view.svg.removeEventListener('keydown', onKeydown);
            board.destroy();
            live.remove();
        },
    };

    return api;
}

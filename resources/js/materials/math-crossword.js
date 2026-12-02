import {
    cleanPdfText,
    jsonFetch,
    jsonHeaders,
    safeFilename,
    toast,
} from './utils';
import {
    appendPdfFooters,
    createPdfDoc,
    drawPdfCenteredTitle,
    drawPdfSheetFrame,
    ensurePdfSupport,
    setPdfFont,
} from './pdf-helpers';

const MATH_OPERATIONS = ['addition', 'subtraction', 'multiplication', 'division'];
const BOARD_BORDER = 1;
const MIN_CELL = 24;
const MIN_GLYPH = 11;
const GLYPH_ADVANCE = 0.65;
const CELL_INSET = 4;
const PDF_MIN_FONT = 7;

window.mathCrosswordMaterial = (config = {}) => ({
    mode: config.mode || 'create',
    routes: config.routes || {},
    labels: config.labels || {},
    data: config.savedMaterial?.payload?.data || null,
    saved: config.savedMaterial || null,
    showAnswers: false,
    pdfModalOpen: false,
    pdfAnswersIncluded: true,
    pdfBusy: false,
    deleteModalOpen: false,
    solvedNotified: false,
    busy: false,
    redirecting: false,
    boardWidth: 720,
    cellSize: 32,
    resizeFrame: 0,
    resizeHandler: null,
    activeCell: null,
    activeDirection: 'across',
    cellDetails: [],
    inputs: {},
    form: {
        operations: Array.isArray(config.savedMaterial?.payload?.builder?.operations)
            ? config.savedMaterial.payload.builder.operations
            : ['addition'],
        digits: Number(config.savedMaterial?.payload?.builder?.digits || config.savedMaterial?.payload?.data?.config?.digits || 1),
        question_count: Number(config.savedMaterial?.payload?.builder?.question_count || config.savedMaterial?.payload?.data?.config?.question_count || 15),
        hide_mode: config.savedMaterial?.payload?.builder?.hide_mode || config.savedMaterial?.payload?.data?.config?.hide_mode || 'random',
    },
    init() {
        this.form.operations = this.normalizeOperations(this.form.operations);

        if (this.data) {
            this.setData(this.data);
        }

        this.$nextTick(() => {
            this.resize();
            this.resizeHandler = () => {
                if (this.resizeFrame) {
                    window.cancelAnimationFrame(this.resizeFrame);
                }

                this.resizeFrame = window.requestAnimationFrame(() => {
                    this.resizeFrame = 0;
                    this.resize();
                });
            };
            window.addEventListener('resize', this.resizeHandler, { passive: true });
            window.addEventListener('orientationchange', this.resizeHandler, { passive: true });
        });
    },
    normalizeOperations(value) {
        const items = Array.isArray(value) ? value : [value];
        const normalized = items
            .map((item) => String(item || ''))
            .filter((item, index, list) => item !== '' && MATH_OPERATIONS.includes(item) && list.indexOf(item) === index);

        return normalized.length ? normalized : ['addition'];
    },
    pdfTitle() {
        return cleanPdfText(this.data?.metadata?.topic, this.labels.title);
    },
    toggleOperation(operation) {
        const key = String(operation || '');
        const selected = this.normalizeOperations(this.form.operations);

        if (!key) {
            return;
        }

        if (selected.includes(key)) {
            if (selected.length === 1) {
                return;
            }

            this.form.operations = selected.filter((item) => item !== key);
            return;
        }

        this.form.operations = [...selected, key];
    },
    isOperationSelected(operation) {
        return this.normalizeOperations(this.form.operations).includes(String(operation || ''));
    },
    boardViewportWidth() {
        const boardStage = this.$refs.boardWrap?.closest('.crossword-stage-board');
        const source = boardStage || this.$refs.boardWrap?.parentElement || this.$refs.boardWrap;

        return Math.max(216, Number(source?.clientWidth || 720));
    },
    boardPadding() {
        const viewportWidth = window.innerWidth || 1024;

        if (viewportWidth <= 390) {
            return 10;
        }

        if (viewportWidth <= 640) {
            return 12;
        }

        return 22;
    },
    resize() {
        this.boardWidth = this.boardViewportWidth();
        this.cellSize = this.computeCellSize();
    },
    async generate() {
        if (this.busy || this.redirecting) {
            return;
        }

        this.busy = true;

        try {
            const payload = await jsonFetch(this.routes.generate, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({
                    operations: this.normalizeOperations(this.form.operations),
                    digits: Number(this.form.digits || 1),
                    question_count: Number(this.form.question_count || 15),
                    hide_mode: this.form.hide_mode || 'random',
                    save_generated: true,
                }),
            });

            if (!payload.view_url) {
                throw new Error(this.labels.redirectMissing || 'Redirect URL missing');
            }

            this.redirecting = true;
            window.location.assign(payload.view_url);
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.busy = false;
        }
    },
    setData(data) {
        this.data = this.normalizeData(JSON.parse(JSON.stringify(data || {})));
        this.showAnswers = false;
        this.initializeGameplay();
        this.$nextTick(() => this.resize());
    },
    normalizeData(data) {
        data = data?.data || data;
        data.grid ||= { width: 1, height: 1, cells: [[null]], words: [], hiddenCells: [] };
        data.grid.words = Array.isArray(data.grid.words) ? data.grid.words : [];
        data.grid.cells = Array.isArray(data.grid.cells) ? data.grid.cells : [[null]];
        data.grid.hiddenCells = Array.isArray(data.grid.hiddenCells) ? data.grid.hiddenCells : [];
        data.config ||= {};
        data.metadata ||= {};
        data.clues ||= this.rebuildClues(data.grid.words);

        return data;
    },
    rebuildClues(words = this.data?.grid?.words || []) {
        const across = [];
        const down = [];

        words.forEach((word) => {
            const entry = {
                number: Number(word.number || 0),
                clue: String(word.clue || ''),
                word: String(word.word || ''),
                direction: String(word.direction || 'across'),
                operation: String(word.operation || ''),
            };

            if (entry.direction === 'down') {
                down.push(entry);
            } else {
                across.push(entry);
            }
        });

        across.sort((left, right) => left.number - right.number);
        down.sort((left, right) => left.number - right.number);

        return { across, down };
    },
    hiddenCellSet() {
        return new Set((this.data?.grid?.hiddenCells || []).map((item) => String(item || '')));
    },
    splitTokens(value = '') {
        return String(value || '')
            .replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '')
            .replaceAll(' ', '')
            .match(/\p{Nd}+|_+|[^\p{Nd}_]/gu) || [];
    },
    isDigitToken(token) {
        return /^\d+$/.test(String(token || ''));
    },
    displayToken(token) {
        const value = String(token || '');

        if (value === 'x' || value === 'X' || value === '*') {
            return '\u00d7';
        }

        if (value === '/') {
            return '\u00f7';
        }

        return value;
    },
    tokenType(token) {
        const value = String(token || '');

        if (/^\d+$/.test(value)) {
            return 'number';
        }

        if (value === '=') {
            return 'equals';
        }

        return ['+', '-', 'x', 'X', '*', '/'].includes(value) ? 'operator' : 'other';
    },
    operatorTone(token) {
        const value = String(token || '');

        if (value === '+') {
            return 'addition';
        }

        if (value === '-') {
            return 'subtraction';
        }

        if (value === 'x' || value === 'X' || value === '*') {
            return 'multiplication';
        }

        if (value === '/') {
            return 'division';
        }

        return '';
    },
    formatExpression(value) {
        return this.splitTokens(String(value || '').replace(/\s+/g, ''))
            .map((token) => this.displayToken(token))
            .join(' ')
            .trim();
    },
    prettifyExpression(value) {
        return this.formatExpression(value);
    },
    initializeGameplay() {
        const height = Number(this.data?.grid?.height || this.data?.grid?.cells?.length || 0);
        const width = Number(this.data?.grid?.width || this.data?.grid?.cells?.[0]?.length || 0);
        const hiddenCells = this.hiddenCellSet();
        this.inputs = {};
        this.cellDetails = Array.from({ length: height }, () => Array.from({ length: width }, () => null));

        (this.data?.grid?.words || []).forEach((word) => {
            const tokens = this.splitTokens(word.word);

            tokens.forEach((token, index) => {
                const col = word.direction === 'down' ? Number(word.x) : Number(word.x) + index;
                const row = word.direction === 'down' ? Number(word.y) + index : Number(word.y);

                if (!this.cellDetails[row] || col < 0 || col >= width) {
                    return;
                }

                const key = this.cellKey(row, col);
                const editable = this.isDigitToken(token) && hiddenCells.has(key);
                const type = this.tokenType(token);
                const detail = this.cellDetails[row][col] || {
                    row,
                    col,
                    solution: token,
                    visibleToken: editable ? '' : token,
                    editable,
                    type,
                    tone: type === 'operator' ? this.operatorTone(token) : '',
                    entries: [],
                };

                detail.solution = token;
                detail.visibleToken = editable ? '' : token;
                detail.editable = detail.editable || editable;
                detail.type = type;
                detail.tone = type === 'operator' ? this.operatorTone(token) : '';
                detail.entries.push({
                    number: Number(word.number || 0),
                    direction: String(word.direction || 'across'),
                    clue: String(word.clue || ''),
                    word: String(word.word || ''),
                    operation: String(word.operation || ''),
                    index,
                    length: tokens.length,
                });

                this.cellDetails[row][col] = detail;
            });
        });

        const firstWord = this.data?.grid?.words?.[0] || null;
        const firstEditable = this.editableCellsForWord(firstWord)[0] || null;
        const firstCell = this.cellsForWord(firstWord)[0] || null;
        const target = firstEditable || firstCell;

        if (!target) {
            this.activeCell = null;
            return;
        }

        this.activateCell(target.row, target.col, { focus: false });
    },
    cellInfo(row, col) {
        return this.cellDetails?.[row]?.[col] || null;
    },
    cellKey(row, col) {
        return `${row}:${col}`;
    },
    hasCell(row, col) {
        return this.cellInfo(row, col) !== null;
    },
    isEditableCell(row, col) {
        return Boolean(this.cellInfo(row, col)?.editable);
    },
    cellMaxLength(row, col) {
        return Math.max(1, String(this.cellInfo(row, col)?.solution || '').length || 1);
    },
    cellPlaceholder(row, col) {
        if (this.showAnswers || !this.isEditableCell(row, col)) {
            return '';
        }

        return '_'.repeat(this.cellMaxLength(row, col));
    },
    computeCellSize() {
        if (!this.data?.grid) {
            return 32;
        }

        const width = Math.max(1, Number(this.data.grid.width || 1));
        const height = Math.max(1, Number(this.data.grid.height || 1));
        const viewportWidth = window.innerWidth || 1024;
        const mobile = viewportWidth <= 640;
        const narrowMobile = viewportWidth <= 390;
        const horizontalPadding = this.boardPadding();
        const availableWidth = Math.max(160, this.boardWidth - (horizontalPadding + BOARD_BORDER) * 2);
        const availableHeight = mobile
            ? Math.max(narrowMobile ? 220 : 250, Math.min(window.innerHeight * (narrowMobile ? 0.42 : 0.5), 420))
            : Math.max(360, Math.min(window.innerHeight * 0.8, 820));
        const raw = Math.floor(Math.min(availableWidth / width, availableHeight / height));
        const floor = Math.max(MIN_CELL, Math.ceil(this.longestTokenLength() * GLYPH_ADVANCE * MIN_GLYPH + CELL_INSET));

        return Math.max(floor, Math.min(mobile ? (narrowMobile ? 34 : 40) : 52, raw));
    },
    longestTokenLength() {
        return this.cellDetails.flat().reduce((longest, detail) => Math.max(longest, String(detail?.solution || '').length), 1);
    },
    boardWrapStyle() {
        if (!this.data?.grid) {
            return '';
        }

        const width = Number(this.data.grid.width || 1);
        const height = Number(this.data.grid.height || 1);
        const boardPadding = this.boardPadding();
        const boardWidth = width * this.cellSize + (boardPadding + BOARD_BORDER) * 2;
        const boardHeight = height * this.cellSize + (boardPadding + BOARD_BORDER) * 2;

        return `--cw-cell:${this.cellSize}px;--cw-cols:${width};--cw-rows:${height};--cw-board-padding:${boardPadding}px;--cw-board-width:${boardWidth}px;--cw-board-height:${boardHeight}px;width:min(100%,${boardWidth}px);min-height:${boardHeight}px;`;
    },
    boardStyle() {
        return `grid-template-columns:repeat(${Number(this.data?.grid?.width || 1)},var(--cw-cell));`;
    },
    cellStyle(row, col) {
        return `grid-column:${Number(col) + 1};grid-row:${Number(row) + 1};width:var(--cw-cell);height:var(--cw-cell);`;
    },
    letterStyle(row, col) {
        const detail = this.cellInfo(row, col);
        const content = String(this.displayCellValue(row, col) || detail?.solution || '');
        const scale = content.length > 2 ? 0.27 : content.length > 1 ? 0.34 : 0.52;
        const minimum = content.length > 1 ? 8 : 10;
        const spacing = content.length > 1 ? '-0.04em' : '0';
        const length = Math.max(1, content.length);
        const fit = Math.floor((this.cellSize - CELL_INSET) / (length * GLYPH_ADVANCE));

        return `font-size:${Math.max(MIN_GLYPH, Math.min(fit, Math.max(minimum, Math.round(this.cellSize * scale))))}px;--cw-glyph-scale:${scale};--cw-token-len:${length};line-height:1;letter-spacing:${spacing};`;
    },
    displayCellValue(row, col) {
        const detail = this.cellInfo(row, col);

        if (!detail) {
            return '';
        }

        if (this.showAnswers) {
            return this.displayToken(detail.solution);
        }

        return detail.editable
            ? (this.inputs[this.cellKey(row, col)] || '')
            : this.displayToken(detail.visibleToken);
    },
    cellsForWord(word) {
        if (!word) {
            return [];
        }

        return this.splitTokens(word.word).map((_, index) => ({
            row: word.direction === 'down' ? Number(word.y) + index : Number(word.y),
            col: word.direction === 'down' ? Number(word.x) : Number(word.x) + index,
        }));
    },
    editableCellsForWord(word) {
        return this.cellsForWord(word).filter((cell) => this.isEditableCell(cell.row, cell.col));
    },
    wordBy(direction, number) {
        return (this.data?.grid?.words || []).find((word) => word.direction === direction && Number(word.number || 0) === Number(number || 0)) || null;
    },
    activeEntry() {
        if (!this.activeCell) {
            return null;
        }

        const detail = this.cellInfo(this.activeCell.row, this.activeCell.col);

        return detail?.entries.find((entry) => entry.direction === this.activeDirection) || detail?.entries[0] || null;
    },
    cellsForEntry(entry = this.activeEntry()) {
        if (!entry) {
            return [];
        }

        return this.cellsForWord(this.wordBy(entry.direction, entry.number));
    },
    editableCellsForEntry(entry = this.activeEntry()) {
        return this.cellsForEntry(entry).filter((cell) => this.isEditableCell(cell.row, cell.col));
    },
    wordSequence() {
        return (this.data?.grid?.words || [])
            .map((word, index) => ({
                direction: String(word.direction || 'across'),
                number: Number(word.number || index + 1),
                sortKey: `${String(word.direction || 'across')}:${Number(word.number || index + 1)}`,
            }))
            .filter((item, index, list) => list.findIndex((entry) => entry.sortKey === item.sortKey) === index);
    },
    activateCell(row, col, { preferredDirection = null, focus = true } = {}) {
        const detail = this.cellInfo(row, col);

        if (!detail) {
            return;
        }

        const directions = detail.entries.map((entry) => entry.direction);
        let direction = preferredDirection && directions.includes(preferredDirection) ? preferredDirection : '';

        if (!direction) {
            direction = directions.includes(this.activeDirection) ? this.activeDirection : directions[0];
        }

        this.activeDirection = direction || 'across';
        this.activeCell = { row: Number(row), col: Number(col) };

        if (focus && detail.editable && !this.showAnswers) {
            this.$nextTick(() => this.focusCell(row, col));
        }
    },
    focusCell(row, col) {
        this.$root.querySelector(`[data-cw-cell="${this.cellKey(row, col)}"]`)?.focus?.();
    },
    toggleActiveDirection(row, col) {
        const detail = this.cellInfo(row, col);

        if (!detail || detail.entries.length < 2) {
            return;
        }

        const currentIndex = detail.entries.findIndex((entry) => entry.direction === this.activeDirection);
        const nextEntry = detail.entries[(currentIndex + 1 + detail.entries.length) % detail.entries.length] || detail.entries[0];

        this.activateCell(row, col, {
            preferredDirection: nextEntry?.direction || detail.entries[0]?.direction || 'across',
            focus: this.isEditableCell(row, col) && !this.showAnswers,
        });
    },
    handleCellClick(row, col) {
        if (this.isCellActive(row, col)) {
            this.toggleActiveDirection(row, col);
            return;
        }

        this.activateCell(row, col, { focus: this.isEditableCell(row, col) });
    },
    handleCellFocus(row, col) {
        this.activateCell(row, col, { focus: false });
    },
    selectWord(direction, number, { focus = true } = {}) {
        const word = this.wordBy(direction, number);

        if (!word) {
            return;
        }

        const editableCells = this.editableCellsForWord(word);
        const firstEmpty = editableCells.find((cell) => !this.inputs[this.cellKey(cell.row, cell.col)]);
        const target = firstEmpty || editableCells[0] || this.cellsForWord(word)[0];

        if (!target) {
            return;
        }

        this.activateCell(target.row, target.col, {
            preferredDirection: direction,
            focus: focus && this.isEditableCell(target.row, target.col),
        });
    },
    relativeEditableCell(offset) {
        const cells = this.editableCellsForEntry();

        if (!this.activeCell || !cells.length) {
            return null;
        }

        const index = cells.findIndex((cell) => Number(cell.row) === Number(this.activeCell.row) && Number(cell.col) === Number(this.activeCell.col));

        if (index < 0) {
            return null;
        }

        return cells[index + offset] || null;
    },
    moveWithinEntry(offset) {
        const cell = this.relativeEditableCell(offset);

        if (cell) {
            this.activateCell(cell.row, cell.col, {
                preferredDirection: this.activeDirection,
                focus: true,
            });
        }
    },
    moveWord(offset) {
        const sequence = this.wordSequence();

        if (!sequence.length) {
            return;
        }

        const active = this.activeEntry();
        const currentIndex = sequence.findIndex((item) => active && item.direction === active.direction && item.number === Number(active.number || 0));
        const baseIndex = currentIndex >= 0 ? currentIndex : 0;
        const nextIndex = (baseIndex + offset + sequence.length) % sequence.length;
        const next = sequence[nextIndex];

        this.selectWord(next.direction, next.number);
    },
    moveOnGrid(dx, dy) {
        if (!this.activeCell) {
            return;
        }

        const width = Number(this.data?.grid?.width || 0);
        const height = Number(this.data?.grid?.height || 0);
        let row = Number(this.activeCell.row);
        let col = Number(this.activeCell.col);

        while (true) {
            row += dy;
            col += dx;

            if (row < 0 || row >= height || col < 0 || col >= width) {
                return;
            }

            if (this.hasCell(row, col)) {
                this.activateCell(row, col, {
                    preferredDirection: dx !== 0 ? 'across' : 'down',
                    focus: this.isEditableCell(row, col),
                });
                return;
            }
        }
    },
    isCellActive(row, col) {
        return this.activeCell && Number(this.activeCell.row) === Number(row) && Number(this.activeCell.col) === Number(col);
    },
    isCellInActiveWord(row, col) {
        return this.cellsForEntry().some((cell) => Number(cell.row) === Number(row) && Number(cell.col) === Number(col));
    },
    isCellCorrect(row, col) {
        if (!this.isEditableCell(row, col)) {
            return false;
        }

        const detail = this.cellInfo(row, col);
        const value = String(this.inputs[this.cellKey(row, col)] || '');

        return String(detail?.solution || '') !== '' && value !== '' && value === String(detail?.solution || '');
    },
    allSolved() {
        let hasEditable = false;

        for (let row = 0; row < this.cellDetails.length; row += 1) {
            const cells = this.cellDetails[row] || [];

            for (let col = 0; col < cells.length; col += 1) {
                const detail = cells[col];
                if (!detail || !detail.editable) {
                    continue;
                }

                hasEditable = true;
                const value = String(this.inputs[this.cellKey(row, col)] || '');
                if (value === '' || value !== String(detail.solution || '')) {
                    return false;
                }
            }
        }

        return hasEditable;
    },
    checkSolved() {
        if (this.showAnswers) {
            return;
        }

        const solved = this.allSolved();

        if (solved && !this.solvedNotified) {
            this.solvedNotified = true;
            this.celebrateSolved();
        } else if (!solved) {
            this.solvedNotified = false;
        }
    },
    celebrateSolved() {
        try {
            this.beep();
            this.$store?.toasts?.push({
                type: 'success',
                message: this.labels.solved || "Barobar! Barcha javoblar to'g'ri.",
            });
        } catch (_) {
            // Toast store may be unavailable during teardown; ignore.
        }
    },
    beep() {
        try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                return;
            }

            const context = new AudioContextClass();
            const oscillator = context.createOscillator();
            const gain = context.createGain();
            oscillator.frequency.value = 660;
            gain.gain.setValueAtTime(0.06, context.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.25);
            oscillator.connect(gain).connect(context.destination);
            oscillator.start();
            oscillator.stop(context.currentTime + 0.26);
            oscillator.addEventListener('ended', () => void context.close());
        } catch (_) {
            // Audio not permitted; ignore.
        }
    },
    cellClasses(row, col) {
        const detail = this.cellInfo(row, col);

        if (!detail) {
            return 'crossword-cell crossword-cell--blocked';
        }

        const states = ['crossword-cell'];

        if (!detail.editable) {
            states.push('crossword-cell--fixed');
        }

        if (detail.type === 'operator') {
            states.push('crossword-cell--math-operator');

            if (detail.tone) {
                states.push(`crossword-cell--math-operator-${detail.tone}`);
            }
        } else if (detail.type === 'equals') {
            states.push('crossword-cell--math-equals');
        } else if (!detail.editable) {
            states.push('crossword-cell--math-number');
        }

        if (this.isCellInActiveWord(row, col)) {
            states.push('crossword-cell--in-word');
        }

        if (this.isCellCorrect(row, col)) {
            states.push('crossword-cell--correct');
        }

        if (this.showAnswers) {
            states.push('crossword-cell--revealed');
        }

        if (this.isCellActive(row, col)) {
            states.push('crossword-cell--active');
        }

        return states.join(' ');
    },
    inputAriaLabel(row, col) {
        const detail = this.cellInfo(row, col);
        const entry = detail?.entries.find((item) => item.direction === this.activeDirection) || detail?.entries[0];

        if (!entry) {
            return '';
        }

        const direction = entry.direction === 'down' ? this.labels.down : this.labels.across;
        const clue = this.showAnswers
            ? this.formatExpression(entry.word)
            : this.prettifyExpression(entry.clue || entry.word);

        return `${direction}: ${clue}`;
    },
    sanitizeCellInput(value, row, col) {
        return String(value || '')
            .replace(/\D/g, '')
            .slice(0, this.cellMaxLength(row, col));
    },
    handleCellInput(row, col, event) {
        if (this.showAnswers || !this.isEditableCell(row, col)) {
            return;
        }

        this.activateCell(row, col, { focus: false });
        const value = this.sanitizeCellInput(event.target.value, row, col);

        if (!value) {
            delete this.inputs[this.cellKey(row, col)];
            event.target.value = '';
            this.checkSolved();
            return;
        }

        this.inputs[this.cellKey(row, col)] = value;
        event.target.value = value;
        this.checkSolved();

        if (value.length >= this.cellMaxLength(row, col)) {
            this.moveWithinEntry(1);
        }
    },
    handleCellPaste(row, col, event) {
        if (this.showAnswers || !this.isEditableCell(row, col)) {
            return;
        }

        event.preventDefault();
        const digits = String(event.clipboardData?.getData('text') || '').replace(/\D/g, '');

        if (!digits) {
            return;
        }

        this.applySequentialInput(row, col, digits);
    },
    applySequentialInput(row, col, digits) {
        const cells = this.editableCellsForEntry();
        const startIndex = cells.findIndex((cell) => Number(cell.row) === Number(row) && Number(cell.col) === Number(col));

        if (startIndex < 0) {
            return;
        }

        let cursor = 0;
        let lastTarget = cells[startIndex];
        let filledCount = 0;

        for (let offset = startIndex; offset < cells.length; offset += 1) {
            const cell = cells[offset];
            const maxLength = this.cellMaxLength(cell.row, cell.col);
            const chunk = digits.slice(cursor, cursor + maxLength);

            if (!chunk) {
                break;
            }

            this.inputs[this.cellKey(cell.row, cell.col)] = chunk;
            lastTarget = cell;
            cursor += chunk.length;
            filledCount += 1;

            if (chunk.length < maxLength) {
                break;
            }
        }

        const nextCell = cells[startIndex + filledCount] || lastTarget;

        if (nextCell) {
            this.activateCell(nextCell.row, nextCell.col, {
                preferredDirection: this.activeDirection,
                focus: true,
            });
        }
    },
    clearCell(row, col) {
        delete this.inputs[this.cellKey(row, col)];
        this.$nextTick(() => this.focusCell(row, col));
    },
    handleBackspace(row, col) {
        const key = this.cellKey(row, col);
        const value = String(this.inputs[key] || '');

        if (value) {
            const nextValue = value.slice(0, -1);

            if (nextValue) {
                this.inputs[key] = nextValue;
            } else {
                delete this.inputs[key];
            }

            this.$nextTick(() => this.focusCell(row, col));
            return;
        }

        const previous = this.relativeEditableCell(-1);

        if (!previous) {
            return;
        }

        const previousKey = this.cellKey(previous.row, previous.col);
        const previousValue = String(this.inputs[previousKey] || '');

        if (previousValue.length > 1) {
            this.inputs[previousKey] = previousValue.slice(0, -1);
        } else {
            delete this.inputs[previousKey];
        }

        this.activateCell(previous.row, previous.col, {
            preferredDirection: this.activeDirection,
            focus: true,
        });
    },
    handleCellKeydown(row, col, event) {
        if (event.key === 'Tab') {
            event.preventDefault();
            this.moveWord(event.shiftKey ? -1 : 1);
            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            this.toggleActiveDirection(row, col);
            return;
        }

        if (this.showAnswers) {
            return;
        }

        if (event.key === ' ') {
            event.preventDefault();
            this.moveWithinEntry(event.shiftKey ? -1 : 1);
            return;
        }

        if (event.key === 'Backspace') {
            event.preventDefault();
            this.handleBackspace(row, col);
            return;
        }

        if (event.key === 'Delete') {
            event.preventDefault();
            this.clearCell(row, col);
            return;
        }

        if (event.key === 'ArrowRight') {
            event.preventDefault();
            this.moveOnGrid(1, 0);
            return;
        }

        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            this.moveOnGrid(-1, 0);
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            this.moveOnGrid(0, 1);
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            this.moveOnGrid(0, -1);
        }
    },
    destroy() {
        if (!this.saved?.uuid) {
            return;
        }

        // Open the shared confirm modal instead of a native browser confirm().
        this.deleteModalOpen = true;
    },
    closeDeleteModal() {
        this.deleteModalOpen = false;
    },
    async confirmDestroy() {
        if (!this.saved?.uuid) {
            return;
        }

        this.deleteModalOpen = false;

        await jsonFetch(this.routes.destroy.replace('__UUID__', this.saved.uuid), {
            method: 'DELETE',
            headers: jsonHeaders(),
        });

        window.location.assign(this.routes.savedIndex);
    },
    openPdfModal() {
        if (!this.data) {
            return;
        }

        this.pdfAnswersIncluded = true;
        this.pdfModalOpen = true;
    },
    closePdfModal() {
        this.pdfModalOpen = false;
    },
    async confirmPdfDownload() {
        const withAnswers = Boolean(this.pdfAnswersIncluded);
        this.pdfModalOpen = false;
        await this.downloadPdf(withAnswers);
    },
    async downloadPdf(withAnswers = false) {
        if (!this.data || this.pdfBusy) {
            return;
        }

        this.pdfBusy = true;

        try {
            await ensurePdfSupport();
            await new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
            const doc = await createPdfDoc({ orientation: 'portrait', unit: 'mm', format: 'a4' });
            this.drawPdf(doc, Boolean(withAnswers));
            doc.save(`EduGames-math-crossword-${safeFilename(this.data?.metadata?.topic || this.labels.title, 'math-crossword')}.pdf`);
        } catch (error) {
            toast('danger', error.message || 'PDF export failed');
        } finally {
            this.pdfBusy = false;
        }
    },
    drawPdf(doc, answers) {
        const grid = this.data.grid;
        this.drawPdfQuestionPage(doc, grid);

        if (answers) {
            doc.addPage();
            this.drawPdfAnswerPage(doc, grid);
        }

        appendPdfFooters(doc, this.labels.footer, { margin: 18, showPageNumbers: true });
    },
    drawPdfQuestionPage(doc, grid) {
        const pw = doc.internal.pageSize.getWidth();
        const ph = doc.internal.pageSize.getHeight();
        const margin = 18;
        const contentW = pw - margin * 2;
        const footerY = ph - 18;
        const topic = this.pdfTitle();

        drawPdfSheetFrame(doc, pw, ph, { margin });
        setPdfFont(doc, 'bold');
        const titleLayout = drawPdfCenteredTitle(doc, topic, pw / 2, 18, contentW, {
            maxFont: 18,
            minFont: 11,
            maxLines: 3,
            fallback: this.labels.title,
        });

        setPdfFont(doc, 'normal');
        doc.setFontSize(11);
        doc.setTextColor(100, 100, 100);
        const subtitleY = titleLayout.endY + 6;
        const count = Number(this.data?.metadata?.placedQuestionCount || grid.words?.length || 0);
        const countLabel = String(this.labels.examplesCount || ':count').replace(':count', String(count));
        doc.text(countLabel, pw / 2, subtitleY, { align: 'center' });

        doc.setFontSize(10);
        doc.setTextColor(60, 60, 60);
        const infoY = subtitleY + 8;
        doc.text(`${this.labels.studentName}: ___________________`, margin, infoY);
        doc.text(`${this.labels.date}: __________`, pw - margin - 40, infoY);

        const topY = infoY + 9;
        const availableHeight = Math.max(20, footerY - topY);
        const layout = this.calcPdfGridLayout(grid, contentW, availableHeight, topY, margin);
        this.drawPdfGrid(doc, grid, layout.startX, layout.startY, layout.cellSize, false);
        doc.setTextColor(0, 0, 0);
    },
    drawPdfAnswerPage(doc, grid) {
        const pw = doc.internal.pageSize.getWidth();
        const ph = doc.internal.pageSize.getHeight();
        const margin = 18;
        const contentW = pw - margin * 2;
        const topic = this.pdfTitle();

        drawPdfSheetFrame(doc, pw, ph, { margin });
        setPdfFont(doc, 'bold');
        const titleLayout = drawPdfCenteredTitle(doc, topic, pw / 2, 18, contentW, {
            maxFont: 18,
            minFont: 11,
            maxLines: 3,
            fallback: this.labels.title,
        });

        setPdfFont(doc, 'normal');
        doc.setFontSize(14);
        doc.setTextColor(100, 100, 100);
        const answersLabelY = titleLayout.endY + 7;
        doc.text(this.labels.answerKey || this.labels.answers, pw / 2, answersLabelY, { align: 'center' });

        const answersTopY = answersLabelY + 7;
        const availableHeight = Math.max(20, ph - answersTopY - 20);
        const layout = this.calcPdfGridLayout(grid, contentW, availableHeight, answersTopY, margin);
        this.drawPdfGrid(doc, grid, layout.startX, layout.startY, layout.cellSize, true);
        doc.setTextColor(0, 0, 0);
    },
    calcPdfGridLayout(grid, availableWidth, availableHeight, topY, margin) {
        let cellSize = Math.min(availableWidth / Math.max(1, grid.width), availableHeight / Math.max(1, grid.height));
        cellSize = Math.max(5, Math.min(13, cellSize));
        const gridWidth = grid.width * cellSize;
        const gridHeight = grid.height * cellSize;

        return {
            cellSize,
            startX: margin + (availableWidth - gridWidth) / 2,
            startY: topY + Math.max(0, (availableHeight - gridHeight) / 2),
            gridWidth,
            gridHeight,
        };
    },
    pdfCellTheme(value, isHidden, answers) {
        const type = this.tokenType(value);

        if (isHidden && !answers) {
            return {
                fill: [255, 255, 255],
                border: [203, 213, 225],
                text: [15, 23, 42],
            };
        }

        if (type === 'equals') {
            return {
                fill: [241, 245, 249],
                border: [203, 213, 225],
                text: [71, 85, 105],
            };
        }

        if (type === 'operator') {
            const tone = this.operatorTone(value);

            if (tone === 'addition') {
                return {
                    fill: [219, 234, 254],
                    border: [96, 165, 250],
                    text: [29, 78, 216],
                };
            }

            if (tone === 'subtraction') {
                return {
                    fill: [255, 228, 230],
                    border: [253, 164, 175],
                    text: [190, 24, 93],
                };
            }

            if (tone === 'multiplication') {
                return {
                    fill: [254, 243, 199],
                    border: [250, 204, 21],
                    text: [180, 83, 9],
                };
            }

            return {
                fill: [220, 252, 231],
                border: [134, 239, 172],
                text: [21, 128, 61],
            };
        }

        if (!answers && isHidden) {
            return {
                fill: [255, 255, 255],
                border: [203, 213, 225],
                text: [15, 23, 42],
            };
        }

        return {
            fill: [255, 255, 255],
            border: [191, 219, 254],
            text: [15, 23, 42],
        };
    },
    drawPdfGrid(doc, grid, startX, startY, cell, answers) {
        const hiddenCells = this.hiddenCellSet();
        const cellInPoints = cell * 2.83465;
        doc.setLineWidth(Math.max(0.15, Math.min(0.35, cell * 0.04)));

        for (let row = 0; row < grid.height; row += 1) {
            for (let col = 0; col < grid.width; col += 1) {
                const value = grid.cells[row]?.[col];

                if (value == null) {
                    continue;
                }

                const px = startX + col * cell;
                const py = startY + row * cell;
                const isHidden = hiddenCells.has(`${row}:${col}`) && this.isDigitToken(value);
                const theme = this.pdfCellTheme(value, isHidden, answers);

                doc.setDrawColor(...theme.border);
                doc.setFillColor(...theme.fill);
                doc.rect(px, py, cell, cell, 'FD');

                if (!answers && isHidden) {
                    continue;
                }

                const text = cleanPdfText(String(this.displayToken(value)), '').toUpperCase();
                if (!text) {
                    continue;
                }

                setPdfFont(doc, 'bold');
                doc.setTextColor(...theme.text);
                const maxFont = text.length > 1
                    ? Math.max(PDF_MIN_FONT, Math.min(10, cellInPoints * 0.55))
                    : Math.max(PDF_MIN_FONT, Math.min(14, cellInPoints * 0.75));
                const fitWidth = cell * 0.84;
                let fontSize = maxFont;
                doc.setFontSize(fontSize);

                while (fontSize > PDF_MIN_FONT && doc.getTextWidth(text) > fitWidth) {
                    fontSize = Math.max(PDF_MIN_FONT, fontSize - 0.5);
                    doc.setFontSize(fontSize);
                }

                const width = doc.getTextWidth(text);
                const horizontalScale = Math.min(1, fitWidth / width);

                doc.saveGraphicsState();
                doc.text(text, px + (cell - width * horizontalScale) / 2, py + cell / 2 + cell * 0.15, { horizontalScale });
                doc.restoreGraphicsState();
            }
        }

        doc.setTextColor(0, 0, 0);
    },
    print() {
        window.print();
    },
});

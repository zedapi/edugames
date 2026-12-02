import {
    cleanPdfText,
    crosswordWordTokens,
    downStartFitsCrossings,
    jsonFetch,
    jsonHeaders,
    normalizeText,
    safeFilename,
    splitWordTokens,
    outcomeNotice,
    toast,
} from './utils';
import { awaitAttempt, pendingAttempt } from './attempt';
import {
    appendPdfFooters,
    createPdfDoc,
    drawPdfCenteredTitle,
    drawPdfSheetFrame,
    ensurePdfSupport,
    setPdfFont,
} from './pdf-helpers';

window.crosswordMaterial = (config = {}) => ({
    owner: String(config.owner || ''),
    mode: config.mode || 'create',
    routes: config.routes || {},
    labels: config.labels || {},
    data: config.savedMaterial?.payload?.data || null,
    saved: config.savedMaterial || null,
    showAnswers: false,
    showAnswersBeforeEdit: false,
    pdfModalOpen: false,
    pdfAnswersIncluded: true,
    pdfBusy: false,
    editing: false,
    busy: false,
    saving: false,
    redirecting: false,
    waitingMessage: '',
    outcome: null,
    lastSavedSignature: '',
    errors: {},
    boardWidth: 720,
    cellSize: 32,
    form: {
        topic: config.savedMaterial?.payload?.builder?.topic || '',
        word_count: Number(config.savedMaterial?.payload?.builder?.word_count || 8),
        custom_words: config.savedMaterial?.payload?.builder?.custom_words || [],
    },
    customWordFormOpen: false,
    customDraft: {
        word: '',
        clue: '',
    },
    editRows: [],
    editTopic: '',
    activeCell: null,
    activeDirection: 'across',
    cellDetails: [],
    inputs: {},
    init() {
        this.form.custom_words = Array.isArray(this.form.custom_words)
            ? this.form.custom_words
                .map((item) => ({
                    word: normalizeText(item?.word || '').trim(),
                    clue: normalizeText(item?.clue || '').trim(),
                }))
                .filter((item) => item.word !== '' && item.clue !== '')
            : [];
        this.customWordFormOpen = this.form.custom_words.length > 0;

        if (this.data) {
            this.setData(this.data);
            if (this.saved?.uuid) {
                this.lastSavedSignature = this.saveSignature();
            }
        }

        this.$nextTick(() => {
            this.resize();
            window.addEventListener('resize', () => this.resize());
        });

        this.resumePendingAttempt();
    },
    showOutcome(message) {
        this.outcome = outcomeNotice(message, this.labels.savedTitle, this.routes.savedIndex);

        if (!this.outcome) {
            return;
        }

        // She may have scrolled far down the wizard during a wait that runs for minutes, and
        // the notice sits at the top of the page: unseen is the same as never stated.
        // Scrolled, never focused: the region is `aria-live`, so it announces itself, while
        // moving focus here stole keystrokes from whatever she was typing. `scroll-margin-top`
        // on the notice is what keeps it clear of the sticky header.
        this.$nextTick(() => window.requestAnimationFrame(() => {
            const node = this.$refs.outcomeNotice;

            if (!node || node.offsetParent === null) {
                return;
            }

            node.scrollIntoView({ block: 'nearest' });
        }));
    },
    async resumePendingAttempt() {
        const pending = pendingAttempt('crossword', this.owner);

        if (!pending || this.mode !== 'create' || this.busy) {
            return;
        }

        this.outcome = null;
        this.busy = true;

        try {
            this.applyGenerated(await awaitAttempt(pending, {
                kind: 'crossword',
                owner: this.owner,
                timeoutMessage: this.labels.aiWaitEnded,
                onWaiting: (message) => { this.waitingMessage = message || this.labels.generationWaiting || ''; },
            }));
        } catch (error) {
            const outcome = (error instanceof TypeError ? '' : error.message) || this.labels.aiFailed || '';

            this.showOutcome(outcome);
        } finally {
            this.waitingMessage = '';
            this.busy = false;
        }
    },
    resize() {
        const source = this.$refs.boardWrap?.parentElement || this.$refs.boardWrap;
        const viewportWidth = window.innerWidth || 1024;
        const mobileViewport = viewportWidth <= 640;
        const viewportCap = mobileViewport
            ? Math.max(240, viewportWidth - (viewportWidth <= 390 ? 26 : 38))
            : Number(source?.clientWidth || 720);

        this.boardWidth = Math.max(240, Math.min(Number(source?.clientWidth || 720), viewportCap));
        this.cellSize = this.computeCellSize();
    },
    toggleCustomWordForm(force = null) {
        this.customWordFormOpen = typeof force === 'boolean' ? force : !this.customWordFormOpen;

        if (this.customWordFormOpen) {
            this.$nextTick(() => this.$refs.customWordInput?.focus());
        }
    },
    addCustomWord() {
        const word = normalizeText(this.customDraft.word).trim().replace(/\s+/g, '').toUpperCase();
        const clue = normalizeText(this.customDraft.clue).trim();

        if (!word || !clue) {
            return;
        }

        if (this.form.custom_words.length >= 15) {
            return;
        }

        if (this.form.custom_words.some((item) => item.word === word)) {
            this.customDraft.word = '';
            return;
        }

        this.form.custom_words.push({ word, clue });
        this.customDraft.word = '';
        this.customDraft.clue = '';
        this.customWordFormOpen = true;
        this.$nextTick(() => this.$refs.customWordInput?.focus());
    },
    removeCustomWord(index) {
        this.form.custom_words.splice(index, 1);
    },
    async generate() {
        if (this.busy || this.redirecting) {
            return;
        }

        const topic = normalizeText(this.form.topic).trim();
        this.errors = {};

        if (!topic) {
            this.errors.topic = this.labels.topicRequired;
            this.$nextTick(() => this.$refs.topicInput?.focus());
            return;
        }

        this.outcome = null;
        this.busy = true;

        try {
            const payload = await jsonFetch(this.routes.generate, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({
                    topic,
                    word_count: Math.max(5, Math.min(15, Number(this.form.word_count || 8))),
                    save_generated: this.mode === 'create',
                    custom_words: this.form.custom_words
                        .map((item) => ({
                            word: normalizeText(item.word).trim(),
                            clue: normalizeText(item.clue).trim(),
                        }))
                        .filter((item, index, list) => item.word !== ''
                            && item.clue !== ''
                            && list.findIndex((candidate) => candidate.word === item.word) === index),
                }),
            });

            // A 202 carries no material: the status endpoint does, once the job has paid
            // for it. jsonFetch discards the status code, so the body says which it is.
            this.applyGenerated(payload.status === 'queued'
                ? await awaitAttempt(payload, {
                    kind: 'crossword',
                    owner: this.owner,
                    timeoutMessage: this.labels.aiWaitEnded,
                    onWaiting: (message) => { this.waitingMessage = message || this.labels.generationWaiting || ''; },
                })
                : payload);
        } catch (error) {
            const outcome = (error instanceof TypeError ? '' : error.message) || this.labels.aiFailed || '';

            this.showOutcome(outcome);
        } finally {
            this.waitingMessage = '';
            this.busy = false;
        }
    },
    applyGenerated(payload) {
        if (!this.isValidCrossword(payload.data)) {
            throw new Error(this.labels.invalidCrossword);
        }

        if (this.mode === 'create') {
            if (!payload.view_url) {
                throw new Error(this.labels.redirectMissing || 'Redirect URL missing');
            }

            this.redirecting = true;
            window.location.assign(payload.view_url);
            return;
        }

        this.setData(payload.data);
        if (payload.saved) {
            this.saved = payload.saved;
            this.lastSavedSignature = this.saveSignature();
        }
        toast('success', payload.message);
    },
    setData(data) {
        this.data = this.normalizeData(JSON.parse(JSON.stringify(data || {})));
        this.showAnswers = false;
        this.editing = false;
        this.syncEditRows();
        this.initializeGameplay();
        this.$nextTick(() => this.resize());
    },
    normalizeData(data) {
        data = data?.data || data?.crossword || data;
        data.grid ||= { width: 1, height: 1, cells: [[null]], words: [] };
        data.grid.words = Array.isArray(data.grid.words) ? data.grid.words : [];
        data.grid.cells = Array.isArray(data.grid.cells) ? data.grid.cells : [[null]];
        data.metadata ||= {};
        this.normalizeDownWordStarts(data);
        this.trimGridWords(data);
        this.rebuildCells(data);
        this.rebuildClues(data);
        return data;
    },
    normalizeDownWordStarts(target) {
        const words = Array.isArray(target.grid.words) ? target.grid.words : [];
        const height = Number(target.grid.height || target.grid.cells.length || 1);
        const sourceCells = Array.isArray(target.grid.cells) ? target.grid.cells : [];

        words.forEach((word) => {
            if (word.direction !== 'down') {
                return;
            }

            const tokens = crosswordWordTokens(word);
            const x = Number(word.x || 0);
            const currentY = Number(word.y || 0);
            const placement = this.bestDownPlacement(sourceCells, x, currentY, tokens, height);

            if (Number.isFinite(placement) && downStartFitsCrossings(words, word, placement)) {
                word.y = placement;
            }
        });
    },
    trimGridWords(target) {
        const words = Array.isArray(target.grid.words) ? target.grid.words : [];

        if (!words.length) {
            target.grid.width = Math.max(1, Number(target.grid.width || target.grid.cells[0]?.length || 1));
            target.grid.height = Math.max(1, Number(target.grid.height || target.grid.cells.length || 1));
            return;
        }

        let minX = Infinity;
        let minY = Infinity;
        let maxX = -Infinity;
        let maxY = -Infinity;

        words.forEach((word) => {
            const tokens = crosswordWordTokens(word);

            if (!tokens.length) {
                return;
            }

            const x = Number(word.x || 0);
            const y = Number(word.y || 0);
            const endX = word.direction === 'down' ? x : x + tokens.length - 1;
            const endY = word.direction === 'down' ? y + tokens.length - 1 : y;

            minX = Math.min(minX, x);
            minY = Math.min(minY, y);
            maxX = Math.max(maxX, endX);
            maxY = Math.max(maxY, endY);
        });

        if (!Number.isFinite(minX) || !Number.isFinite(minY) || !Number.isFinite(maxX) || !Number.isFinite(maxY)) {
            return;
        }

        words.forEach((word) => {
            word.x = Number(word.x || 0) - minX;
            word.y = Number(word.y || 0) - minY;
        });

        target.grid.width = Math.max(1, maxX - minX + 1);
        target.grid.height = Math.max(1, maxY - minY + 1);
    },
    sourceToken(cells, row, col) {
        const value = cells[row]?.[col];

        return value === null || value === undefined
            ? null
            : normalizeText(value).toUpperCase();
    },
    bestDownPlacement(cells, x, currentY, tokens, height) {
        if (!tokens.length || x < 0 || height < tokens.length) {
            return null;
        }

        const currentScore = this.scoreDownStart(cells, x, currentY, tokens, height);
        let bestForward = { start: currentY, score: currentScore };
        let bestReverse = { start: currentY, score: 0 };

        for (let startY = 0; startY <= height - tokens.length; startY += 1) {
            const forwardScore = this.scoreDownStart(cells, x, startY, tokens, height);
            if (this.isBetterDownCandidate(forwardScore, startY, bestForward, currentY)) {
                bestForward = { start: startY, score: forwardScore };
            }

            const reverseScore = this.scoreDownReverseStart(cells, x, startY, tokens, height);
            if (this.isBetterDownCandidate(reverseScore, startY, bestReverse, currentY)) {
                bestReverse = { start: startY, score: reverseScore };
            }
        }

        const threshold = Math.min(tokens.length, 3);
        const overflowsDownward = currentY < 0 || currentY + tokens.length > height;

        if (bestReverse.score >= threshold && bestReverse.score > bestForward.score) {
            return bestReverse.start;
        }

        if (bestForward.score >= threshold
            && (overflowsDownward || bestForward.score > currentScore || bestForward.start !== currentY)) {
            return bestForward.start;
        }

        const legacyTop = currentY + 1 - tokens.length;
        const legacyReverseScore = this.scoreUpFrom(cells, x, currentY, tokens);
        if (legacyTop >= 0 && legacyReverseScore >= threshold && (overflowsDownward || legacyReverseScore > currentScore)) {
            return legacyTop;
        }

        if (overflowsDownward) {
            return Math.max(0, Math.min(currentY, height - tokens.length));
        }

        return null;
    },
    isBetterDownCandidate(score, startY, best, currentY) {
        if (score !== best.score) {
            return score > best.score;
        }

        if (startY === currentY && best.start !== currentY) {
            return true;
        }

        return Math.abs(startY - currentY) < Math.abs(best.start - currentY);
    },
    scoreDownStart(cells, x, startY, tokens, height) {
        if (startY < 0 || startY + tokens.length > height) {
            return 0;
        }

        return tokens.reduce((score, token, index) => (
            this.sourceToken(cells, startY + index, x) === token ? score + 1 : score
        ), 0);
    },
    scoreDownReverseStart(cells, x, startY, tokens, height) {
        if (startY < 0 || startY + tokens.length > height) {
            return 0;
        }

        return tokens.reduce((score, _token, index) => (
            this.sourceToken(cells, startY + index, x) === tokens[tokens.length - 1 - index] ? score + 1 : score
        ), 0);
    },
    scoreUpFrom(cells, x, bottomY, tokens) {
        if (bottomY - tokens.length + 1 < 0) {
            return 0;
        }

        return tokens.reduce((score, token, index) => (
            this.sourceToken(cells, bottomY - index, x) === token ? score + 1 : score
        ), 0);
    },
    rebuildCells(target = this.data) {
        const height = Number(target.grid.height || target.grid.cells.length || 1);
        const width = Number(target.grid.width || target.grid.cells[0]?.length || 1);
        const next = Array.from({ length: height }, () => Array.from({ length: width }, () => null));

        target.grid.words.forEach((word) => {
            crosswordWordTokens(word).forEach((letter, index) => {
                const x = word.direction === 'down' ? Number(word.x) : Number(word.x) + index;
                const y = word.direction === 'down' ? Number(word.y) + index : Number(word.y);

                if (next[y] && x >= 0 && x < width) {
                    next[y][x] = letter;
                }
            });
        });

        target.grid.cells = next;
    },
    rebuildClues(target = this.data) {
        const across = [];
        const down = [];

        target.grid.words.forEach((word) => {
            const item = {
                number: Number(word.number || 0),
                clue: word.clue || '',
                word: word.word || '',
            };

            (word.direction === 'down' ? down : across).push(item);
        });

        target.clues = {
            across: across.sort((left, right) => left.number - right.number),
            down: down.sort((left, right) => left.number - right.number),
        };
    },
    initializeGameplay() {
        const height = Number(this.data?.grid?.height || this.data?.grid?.cells?.length || 0);
        const width = Number(this.data?.grid?.width || this.data?.grid?.cells?.[0]?.length || 0);
        this.inputs = {};
        this.cellDetails = Array.from({ length: height }, () => Array.from({ length: width }, () => null));

        (this.data?.grid?.words || []).forEach((word) => {
            const tokens = crosswordWordTokens(word);
            tokens.forEach((letter, index) => {
                const col = word.direction === 'down' ? Number(word.x) : Number(word.x) + index;
                const row = word.direction === 'down' ? Number(word.y) + index : Number(word.y);

                if (!this.cellDetails[row] || col < 0 || col >= width) {
                    return;
                }

                const detail = this.cellDetails[row][col] || {
                    row,
                    col,
                    solution: letter,
                    solutions: [],
                    conflict: false,
                    number: '',
                    entries: [],
                };

                detail.solution = letter;
                if (!detail.solutions.includes(letter)) {
                    detail.solutions.push(letter);
                }
                detail.conflict = detail.solutions.length > 1;
                detail.number = detail.number || (index === 0 ? Number(word.number || 0) : '');
                detail.entries.push({
                    number: Number(word.number || 0),
                    direction: word.direction,
                    clue: word.clue || '',
                    index,
                    length: tokens.length,
                });

                this.cellDetails[row][col] = detail;
            });
        });

        const firstWord = [...(this.data?.grid?.words || [])]
            .sort((left, right) => Number(left.number || 0) - Number(right.number || 0) || String(left.direction).localeCompare(String(right.direction)))
            .find(Boolean);

        if (firstWord) {
            this.selectClue(firstWord.direction, firstWord.number, { focus: false });
        } else {
            this.activeCell = null;
        }
    },
    isValidCrossword(data = this.data) {
        const source = data?.data || data?.crossword || data;
        const words = source?.grid?.words;

        if (!Array.isArray(words) || words.length < 1) {
            return false;
        }

        return words.every((word) => ['across', 'down'].includes(word.direction)
            && Number.isFinite(Number(word.x))
            && Number.isFinite(Number(word.y))
            && normalizeText(word.word).trim() !== ''
            && normalizeText(word.clue).trim() !== '');
    },
    numberAt(row, col) {
        return this.cellInfo(row, col)?.number || '';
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
    computeCellSize() {
        if (!this.data?.grid) {
            return 32;
        }

        const width = Number(this.data.grid.width || 1);
        const height = Number(this.data.grid.height || 1);
        const viewportWidth = window.innerWidth || 1024;
        const mobile = viewportWidth <= 640;
        const narrowMobile = viewportWidth <= 390;
        const horizontalPadding = mobile ? (narrowMobile ? 6 : 10) : 24;
        const availableHeight = mobile
            ? Math.max(narrowMobile ? 220 : 260, window.innerHeight * (narrowMobile ? 0.42 : 0.5))
            : Math.max(340, window.innerHeight * 0.66);
        const raw = Math.floor(Math.min((this.boardWidth - horizontalPadding) / width, availableHeight / height));

        return Math.max(
            mobile ? (narrowMobile ? 18 : 20) : 18,
            Math.min(mobile ? (narrowMobile ? 36 : 44) : 48, raw),
        );
    },
    boardWrapStyle() {
        if (!this.data?.grid) {
            return '';
        }

        const width = Number(this.data.grid.width || 1);
        const height = Number(this.data.grid.height || 1);
        const extraPadding = window.innerWidth <= 390 ? 6 : (window.innerWidth <= 640 ? 10 : 24);
        const boardWidth = width * this.cellSize + extraPadding * 2;
        const boardHeight = height * this.cellSize + extraPadding;

        return `--cw-cell:${this.cellSize}px;--cw-cols:${width};--cw-rows:${height};width:min(100%,${boardWidth}px);min-height:${boardHeight}px;`;
    },
    boardStyle() {
        return `grid-template-columns:repeat(${Number(this.data?.grid?.width || 1)},var(--cw-cell));`;
    },
    cellStyle(row, col) {
        return `grid-column:${Number(col) + 1};grid-row:${Number(row) + 1};width:var(--cw-cell);height:var(--cw-cell);`;
    },
    numberStyle() {
        return `font-size:${Math.max(7, Math.round(this.cellSize * 0.25))}px;`;
    },
    letterStyle(row, col) {
        const content = this.displayCellValue(row, col);
        const text = String(content || '');
        const scale = text.length > 2 ? 0.27 : text.length > 1 ? 0.34 : 0.52;
        const minimum = text.length > 1 ? 8 : 10;
        const spacing = text.length > 1 ? '-0.04em' : '0';

        return `font-size:${Math.max(minimum, Math.round(this.cellSize * scale))}px;--cw-glyph-scale:${scale};line-height:1;letter-spacing:${spacing};`;
    },
    toggleEdit() {
        if (!this.data) {
            return;
        }

        if (this.editing) {
            this.cancelEdit();
            return;
        }

        this.showAnswersBeforeEdit = this.showAnswers;
        this.editing = true;
        this.showAnswers = true;
        this.syncEditRows();
    },
    cancelEdit() {
        if (!this.editing) {
            return;
        }

        this.editing = false;
        this.showAnswers = this.showAnswersBeforeEdit;
        this.syncEditRows();
    },
    syncEditRows() {
        this.editTopic = this.data?.metadata?.topic || this.form.topic || '';
        this.editRows = (this.data?.grid?.words || []).map((word, index) => ({
            originalIndex: index,
            number: word.number,
            direction: word.direction,
            length: Number(word.length || splitWordTokens(word.word).length),
            word: word.word,
            clue: word.clue,
        }));
    },
    removeEditRow(index) {
        this.editRows.splice(index, 1);
    },
    currentEditSignature() {
        return JSON.stringify({
            topic: normalizeText(this.editTopic).trim(),
            rows: this.editRows.map((row) => ({
                originalIndex: Number(row.originalIndex),
                direction: row.direction,
                length: Number(row.length || 0),
                word: normalizeText(row.word).trim().replace(/\s+/g, '').toUpperCase(),
                clue: normalizeText(row.clue).trim(),
            })),
        });
    },
    savedEditSignature() {
        return JSON.stringify({
            topic: normalizeText(this.data?.metadata?.topic || this.form.topic || '').trim(),
            rows: (this.data?.grid?.words || []).map((word, index) => ({
                originalIndex: index,
                direction: word.direction,
                length: Number(word.length || splitWordTokens(word.word).length),
                word: normalizeText(word.word).trim().replace(/\s+/g, '').toUpperCase(),
                clue: normalizeText(word.clue).trim(),
            })),
        });
    },
    editingChanged() {
        return this.editing && this.currentEditSignature() !== this.savedEditSignature();
    },
    applyEdits() {
        const topic = normalizeText(this.editTopic).trim();

        if (!topic) {
            return toast('danger', this.labels.topicRequired);
        }

        const originals = this.data.grid.words;
        const cellMap = {};
        const updates = [];

        for (const row of this.editRows) {
            const original = originals[row.originalIndex];

            if (!original) {
                continue;
            }

            const word = normalizeText(row.word).trim().replace(/\s+/g, '').toUpperCase();
            const clue = normalizeText(row.clue).trim();
            const letters = crosswordWordTokens({ word, length: original.length });

            if (!word || !clue) {
                return toast('danger', this.labels.editRequired);
            }

            if (letters.length !== Number(original.length)) {
                return toast('danger', this.labels.lengthMismatch);
            }

            for (let index = 0; index < letters.length; index += 1) {
                const x = original.direction === 'down' ? Number(original.x) : Number(original.x) + index;
                const y = original.direction === 'down' ? Number(original.y) + index : Number(original.y);
                const key = `${x}:${y}`;

                if (cellMap[key] && cellMap[key] !== letters[index]) {
                    return toast('danger', this.labels.intersectionMismatch);
                }

                cellMap[key] = letters[index];
            }

            updates.push({ ...original, word, clue, length: letters.length });
        }

        this.data.grid.words = updates;
        this.data.metadata.topic = topic;
        this.data.metadata.placedWordCount = updates.length;
        this.form.topic = topic;
        this.rebuildCells();
        this.rebuildClues();
        this.editing = false;
        this.showAnswers = this.showAnswersBeforeEdit;
        this.initializeGameplay();
        toast('success', this.labels.editsApplied);
    },
    activateCell(row, col, { preferredDirection = null, toggleIfSame = false, focus = true } = {}) {
        const detail = this.cellInfo(row, col);

        if (!detail) {
            return;
        }

        const availableDirections = detail.entries.map((entry) => entry.direction);
        const isSameCell = this.activeCell && Number(this.activeCell.row) === Number(row) && Number(this.activeCell.col) === Number(col);
        let direction = preferredDirection && availableDirections.includes(preferredDirection) ? preferredDirection : null;

        if (!direction) {
            if (toggleIfSame && isSameCell && availableDirections.length > 1) {
                const alternate = this.activeDirection === 'across' ? 'down' : 'across';
                direction = availableDirections.includes(alternate) ? alternate : availableDirections[0];
            } else if (availableDirections.includes(this.activeDirection)) {
                direction = this.activeDirection;
            } else {
                direction = availableDirections[0];
            }
        }

        this.activeDirection = direction;
        this.activeCell = { row: Number(row), col: Number(col) };

        if (focus) {
            this.$nextTick(() => this.focusCell(row, col));
        }
    },
    focusCell(row, col) {
        const selector = `[data-cw-cell="${this.cellKey(row, col)}"]`;
        this.$root.querySelector(selector)?.focus?.();
    },
    handleCellClick(row, col) {
        this.activateCell(row, col);
    },
    handleCellFocus(row, col) {
        this.activateCell(row, col, { focus: false });
    },
    activeEntry() {
        if (!this.activeCell) {
            return null;
        }

        const detail = this.cellInfo(this.activeCell.row, this.activeCell.col);

        return detail?.entries.find((entry) => entry.direction === this.activeDirection) || detail?.entries[0] || null;
    },
    entryForCellDirection(row, col, direction) {
        return this.cellInfo(row, col)?.entries.find((entry) => entry.direction === direction) || null;
    },
    wordBy(direction, number) {
        return (this.data?.grid?.words || []).find((word) => word.direction === direction && Number(word.number || 0) === Number(number || 0)) || null;
    },
    cellsForWord(word) {
        return crosswordWordTokens(word).map((_, index) => ({
            row: word.direction === 'down' ? Number(word.y) + index : Number(word.y),
            col: word.direction === 'down' ? Number(word.x) : Number(word.x) + index,
        }));
    },
    cellsForEntry(entry = this.activeEntry()) {
        if (!entry) {
            return [];
        }

        const word = this.wordBy(entry.direction, entry.number);

        return word ? this.cellsForWord(word) : [];
    },
    selectClue(direction, number, { focus = true } = {}) {
        const word = this.wordBy(direction, number);

        if (!word) {
            return;
        }

        const cells = this.cellsForWord(word);
        const firstEmpty = cells.find((cell) => !this.inputs[this.cellKey(cell.row, cell.col)]) || cells[0];

        if (!firstEmpty) {
            return;
        }

        this.activateCell(firstEmpty.row, firstEmpty.col, {
            preferredDirection: direction,
            focus,
        });
    },
    clueClasses(direction, number) {
        const active = this.activeEntry();
        const states = ['crossword-clue-button'];

        if (active && active.direction === direction && Number(active.number) === Number(number)) {
            states.push('is-active');
        }

        if (this.entryCorrect(direction, number)) {
            states.push('is-correct');
        }

        return states.join(' ');
    },
    entryCorrect(direction, number) {
        const word = this.wordBy(direction, number);

        if (!word) {
            return false;
        }

        const letters = crosswordWordTokens(word);

        return this.cellsForWord(word).every((cell, index) => {
            const value = this.inputs[this.cellKey(cell.row, cell.col)] || '';
            const detail = this.cellInfo(cell.row, cell.col);

            return value !== '' && (detail?.conflict ? detail.solutions.includes(value) : value === letters[index]);
        });
    },
    solutionForCell(row, col) {
        return this.cellInfo(row, col)?.solution || '';
    },
    conflictClues() {
        const clues = new Map();

        this.cellDetails.flat().filter((detail) => detail?.conflict).forEach((detail) => {
            detail.entries.forEach((entry) => {
                const label = entry.direction === 'down' ? this.labels.down : this.labels.across;
                clues.set(`${entry.number}:${entry.direction}`, `${entry.number} (${label})`);
            });
        });

        return [...clues.values()];
    },
    answerText(row, col) {
        const detail = this.cellInfo(row, col);

        return detail?.conflict ? detail.solutions.join('/') : this.solutionForCell(row, col);
    },
    displayCellValue(row, col) {
        if (this.showAnswers || this.editing) {
            return this.answerText(row, col);
        }

        return this.inputs[this.cellKey(row, col)] || '';
    },
    isCellActive(row, col) {
        return this.activeCell && Number(this.activeCell.row) === Number(row) && Number(this.activeCell.col) === Number(col);
    },
    isCellInActiveWord(row, col) {
        return this.cellsForEntry().some((cell) => Number(cell.row) === Number(row) && Number(cell.col) === Number(col));
    },
    isCellCorrect(row, col) {
        const solutions = this.cellInfo(row, col)?.solutions || [];
        const value = this.inputs[this.cellKey(row, col)] || '';
        return value !== '' && solutions.includes(value);
    },
    cellClasses(row, col) {
        const detail = this.cellInfo(row, col);

        if (!detail) {
            return 'crossword-cell crossword-cell--blocked';
        }

        const states = ['crossword-cell'];

        if (this.isCellInActiveWord(row, col)) {
            states.push('crossword-cell--in-word');
        }

        if (this.isCellCorrect(row, col)) {
            states.push('crossword-cell--correct');
        }

        if (this.showAnswers || this.editing) {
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

        return `${entry.number}. ${entry.direction === 'down' ? this.labels.down : this.labels.across}: ${entry.clue}`;
    },
    normalizeTokenInput(value, expected = '') {
        let token = normalizeText(value || '').toUpperCase();
        token = token.replace(/\s+/g, '');
        token = token.replace(/[\-\u2010-\u2014\u2212\u00AD]/g, '');
        token = token.replace(/[^\p{L}\p{N}']/gu, '');

        if (expected && token.length > expected.length) {
            token = token.slice(0, expected.length);
        }

        return token;
    },
    inputTokens(value) {
        const active = this.activeEntry();
        const word = active ? this.wordBy(active.direction, active.number) : null;
        const letterCells = Boolean(word) && crosswordWordTokens(word).length !== splitWordTokens(word.word).length;

        return splitWordTokens(value, { digraphs: !letterCells });
    },
    handleCellInput(row, col, event) {
        if (this.showAnswers || this.editing) {
            return;
        }

        this.activateCell(row, col, { focus: false });
        const tokens = this.inputTokens(event.target.value || '');

        if (tokens.length > 1) {
            this.applySequentialInput(row, col, tokens);
            event.target.value = this.displayCellValue(row, col);
            return;
        }

        const expected = this.solutionForCell(row, col);
        const value = this.normalizeTokenInput(tokens[0] || '', expected);
        this.inputs[this.cellKey(row, col)] = value;
        event.target.value = value;

        if (value && (!expected || value === expected || !expected.startsWith(value))) {
            this.moveWithinEntry(1);
        }
    },
    handleCellPaste(row, col, event) {
        if (this.showAnswers || this.editing) {
            return;
        }

        event.preventDefault();
        const text = event.clipboardData?.getData('text') || '';
        const tokens = this.inputTokens(text);

        if (!tokens.length) {
            return;
        }

        this.applySequentialInput(row, col, tokens);
    },
    applySequentialInput(row, col, tokens) {
        const active = this.activeEntry();

        if (!active) {
            return;
        }

        const cells = this.cellsForEntry(active);
        const startIndex = cells.findIndex((cell) => Number(cell.row) === Number(row) && Number(cell.col) === Number(col));

        if (startIndex < 0) {
            return;
        }

        tokens.forEach((token, offset) => {
            const cell = cells[startIndex + offset];

            if (!cell) {
                return;
            }

            const expected = this.solutionForCell(cell.row, cell.col);
            this.inputs[this.cellKey(cell.row, cell.col)] = this.normalizeTokenInput(token, expected);
        });

        const nextCell = cells[startIndex + tokens.length] || cells[cells.length - 1];

        if (nextCell) {
            this.activateCell(nextCell.row, nextCell.col, {
                preferredDirection: active.direction,
            });
        }
    },
    relativeCell(offset) {
        const active = this.activeEntry();

        if (!active || !this.activeCell) {
            return null;
        }

        const cells = this.cellsForEntry(active);
        const index = cells.findIndex((cell) => Number(cell.row) === Number(this.activeCell.row) && Number(cell.col) === Number(this.activeCell.col));

        if (index < 0) {
            return null;
        }

        return cells[index + offset] || null;
    },
    moveWithinEntry(offset) {
        const cell = this.relativeCell(offset);

        if (cell) {
            this.activateCell(cell.row, cell.col, {
                preferredDirection: this.activeDirection,
            });
        }
    },
    moveClue(offset) {
        const sequence = [
            ...(this.data?.clues?.across || []).map((item) => ({ direction: 'across', number: Number(item.number || 0) })),
            ...(this.data?.clues?.down || []).map((item) => ({ direction: 'down', number: Number(item.number || 0) })),
        ];

        if (!sequence.length) {
            return;
        }

        const active = this.activeEntry();
        const currentIndex = sequence.findIndex((item) => active && item.direction === active.direction && item.number === Number(active.number || 0));
        const baseIndex = currentIndex >= 0 ? currentIndex : 0;
        const nextIndex = (baseIndex + offset + sequence.length) % sequence.length;
        const next = sequence[nextIndex];

        this.selectClue(next.direction, next.number);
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
                });
                return;
            }
        }
    },
    clearCell(row, col) {
        delete this.inputs[this.cellKey(row, col)];
        this.$nextTick(() => this.focusCell(row, col));
    },
    handleBackspace(row, col) {
        const key = this.cellKey(row, col);

        if (this.inputs[key]) {
            delete this.inputs[key];
            this.$nextTick(() => this.focusCell(row, col));
            return;
        }

        const previous = this.relativeCell(-1);

        if (!previous) {
            return;
        }

        delete this.inputs[this.cellKey(previous.row, previous.col)];
        this.activateCell(previous.row, previous.col, {
            preferredDirection: this.activeDirection,
        });
    },
    handleCellKeydown(row, col, event) {
        if (event.key === 'Tab') {
            event.preventDefault();
            this.moveClue(event.shiftKey ? -1 : 1);
            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            this.activateCell(row, col, { toggleIfSame: true });
            return;
        }

        if (this.showAnswers || this.editing) {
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
    saveSignature() {
        return JSON.stringify({
            builder: this.form,
            data: this.data,
        });
    },
    canSave() {
        return Boolean(this.data)
            && !this.saving
            && (!this.saved?.uuid || this.saveSignature() !== this.lastSavedSignature);
    },
    async save(redirect = false) {
        if (!this.data || !this.isValidCrossword(this.data)) {
            toast('danger', this.labels.invalidCrossword);
            return;
        }

        if (this.saving) {
            return;
        }

        const signature = this.saveSignature();
        if (!redirect && this.saved?.uuid && signature === this.lastSavedSignature) {
            toast('primary', this.labels.noChanges);
            return;
        }

        this.saving = true;

        try {
            const payload = await jsonFetch(this.routes.save, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({
                    item_type: 'crossword',
                    saved_uuid: this.saved?.uuid || null,
                    title: this.data.metadata?.topic || this.form.topic,
                    payload: { version: 3, builder: this.form, data: this.data },
                }),
            });

            this.saved = payload.data;
            this.lastSavedSignature = signature;
            if (!redirect) {
                toast('success', payload.message);
            }

            if (redirect && payload.view_url) {
                window.location.assign(payload.view_url);
            }
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.saving = false;
        }
    },
    async destroy() {
        if (!this.saved?.uuid || !confirm(this.labels.confirmDelete)) {
            return;
        }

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
            doc.save(`EduGames-crossword-${safeFilename(this.data.metadata?.topic, 'crossword')}.pdf`);
        } catch (error) {
            toast('danger', error.message || 'PDF export failed');
        } finally {
            this.pdfBusy = false;
        }
    },
    drawPdf(doc, answers) {
        const grid = this.data.grid;
        const clues = this.data.clues || { across: [], down: [] };
        this.drawPdfQuestionPage(doc, grid, clues);

        if (answers) {
            doc.addPage();
            this.drawPdfAnswerPage(doc, grid);
        }

        appendPdfFooters(doc, this.labels.footer, { margin: 18, showPageNumbers: true });
    },
    drawPdfQuestionPage(doc, grid, clues) {
        const pw = doc.internal.pageSize.getWidth();
        const ph = doc.internal.pageSize.getHeight();
        const margin = 18;
        const contentW = pw - margin * 2;
        const footerY = ph - 18;
        const topic = cleanPdfText(this.data.metadata?.topic, this.labels.crossword);
        const across = Array.isArray(clues.across) ? clues.across : [];
        const down = Array.isArray(clues.down) ? clues.down : [];

        drawPdfSheetFrame(doc, pw, ph, { margin });
        setPdfFont(doc, 'bold');
        const titleLayout = drawPdfCenteredTitle(doc, topic, pw / 2, 18, contentW, {
            maxFont: 18,
            minFont: 11,
            maxLines: 3,
            fallback: this.labels.crossword,
        });

        setPdfFont(doc, 'normal');
        doc.setFontSize(11);
        doc.setTextColor(100, 100, 100);
        const subtitleY = titleLayout.endY + 6;
        const wordCount = Number(this.data.metadata?.placedWordCount || grid.words?.length || 0);
        doc.text(`${wordCount} ${this.labels.words}`, pw / 2, subtitleY, { align: 'center' });

        doc.setFontSize(10);
        doc.setTextColor(60, 60, 60);
        const infoY = subtitleY + 8;
        doc.text(`${this.labels.studentName}: ___________________`, margin, infoY);
        doc.text(`${this.labels.grade}: __________`, margin + 60, infoY);
        doc.text(`${this.labels.date}: __________`, pw - margin - 30, infoY);

        const headerEnd = infoY + 7;
        const totalAvail = footerY - headerEnd;
        const twoColumnWidth = contentW / 2 - 5;
        const gapAfterGrid = 8;
        const clueHeaderHeight = 6;
        let clueFont = 11;
        // The floor stays where it was: a dense puzzle that cannot fit its clues at a
        // larger size drops them silently, and a crossword without clues is unusable.
        const minClueFont = 6.5;
        let bestLayout = null;

        for (let attempt = 0; attempt < 20; attempt += 1) {
            const clueLineHeight = clueFont * 0.3528 * 1.3;
            setPdfFont(doc, 'normal');
            doc.setFontSize(clueFont);

            const countLines = (items) => items.reduce((sum, item) => {
                const clue = cleanPdfText(item?.clue, '');
                return sum + doc.splitTextToSize(`${item.number}. ${clue}`, twoColumnWidth).length;
            }, 0);

            const maxLines = Math.max(countLines(across), countLines(down));
            const cluesHeight = clueHeaderHeight + maxLines * clueLineHeight + 2;
            const gridAvail = Math.max(20, totalAvail - gapAfterGrid - cluesHeight);
            let cellSize = Math.min(contentW / grid.width, gridAvail / grid.height);
            cellSize = Math.max(3, Math.min(16, cellSize));

            const gridHeight = grid.height * cellSize;
            const gridWidth = grid.width * cellSize;
            const neededHeight = gridHeight + gapAfterGrid + cluesHeight;

            if (neededHeight <= totalAvail || clueFont <= minClueFont) {
                bestLayout = {
                    cellSize,
                    startX: margin + (contentW - gridWidth) / 2,
                    startY: headerEnd,
                    gridHeight,
                    clueFont,
                    clueLineHeight,
                    // Leftover height is spent on the gap the clues sit behind, so a small
                    // grid does not leave the page bottom empty with the clues crammed up.
                    slack: Math.max(0, totalAvail - neededHeight),
                };
                break;
            }

            clueFont -= 0.3;
        }

        if (!bestLayout) {
            const fallback = this.calcPdfGridLayout(grid, contentW, totalAvail * 0.55, headerEnd, margin);
            bestLayout = {
                cellSize: fallback.cellSize,
                startX: fallback.startX,
                startY: fallback.startY,
                gridHeight: fallback.gridHeight,
                clueFont: minClueFont,
                clueLineHeight: minClueFont * 0.3528 * 1.3,
                slack: 0,
            };
        }

        this.drawPdfGrid(doc, grid, bestLayout.startX, bestLayout.startY, bestLayout.cellSize, false);

        const cluesGap = gapAfterGrid + Math.min(bestLayout.slack * 0.5, 20);
        const cluesY = bestLayout.startY + bestLayout.gridHeight + cluesGap;
        const maxClueY = footerY;
        const writeColumn = (items, startX) => {
            let currentY = cluesY + clueHeaderHeight;
            setPdfFont(doc, 'normal');
            doc.setFontSize(bestLayout.clueFont);
            doc.setTextColor(40, 40, 40);

            items.forEach((item) => {
                const clue = cleanPdfText(item?.clue, '');
                const lines = doc.splitTextToSize(`${item.number}. ${clue}`, twoColumnWidth);
                if (currentY + lines.length * bestLayout.clueLineHeight > maxClueY) {
                    return;
                }
                doc.text(lines, startX, currentY);
                currentY += lines.length * bestLayout.clueLineHeight + 0.8;
            });
        };

        setPdfFont(doc, 'bold');
        doc.setFontSize(10);
        doc.setTextColor(37, 99, 235);
        if (across.length) {
            doc.text(this.labels.across, margin, cluesY);
        }
        if (down.length) {
            doc.text(this.labels.down, pw / 2 + 5, cluesY);
        }

        writeColumn(across, margin);
        writeColumn(down, pw / 2 + 5);
        doc.setTextColor(0, 0, 0);
    },
    drawPdfAnswerPage(doc, grid) {
        const pw = doc.internal.pageSize.getWidth();
        const ph = doc.internal.pageSize.getHeight();
        const margin = 18;
        const contentW = pw - margin * 2;
        const topic = cleanPdfText(this.data.metadata?.topic, this.labels.crossword);

        drawPdfSheetFrame(doc, pw, ph, { margin });
        setPdfFont(doc, 'bold');
        const titleLayout = drawPdfCenteredTitle(doc, topic, pw / 2, 18, contentW, {
            maxFont: 18,
            minFont: 11,
            maxLines: 3,
            fallback: this.labels.crossword,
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
        let cellSize = Math.min(availableWidth / grid.width, availableHeight / grid.height);
        cellSize = Math.max(4, Math.min(12, cellSize));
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
    drawPdfGrid(doc, grid, startX, startY, cell, answers) {
        const numbers = {};
        grid.words.forEach((word) => {
            numbers[`${word.x}:${word.y}`] = word.number;
        });

        const cellInPoints = cell * 2.83465;
        doc.setDrawColor(100, 116, 139);
        doc.setLineWidth(Math.max(0.15, Math.min(0.35, cell * 0.04)));

        for (let row = 0; row < grid.height; row += 1) {
            for (let col = 0; col < grid.width; col += 1) {
                const value = grid.cells[row]?.[col];

                if (value == null) {
                    continue;
                }

                const px = startX + col * cell;
                const py = startY + row * cell;

                doc.setFillColor(255, 255, 255);
                doc.rect(px, py, cell, cell, 'FD');

                if (numbers[`${col}:${row}`]) {
                    setPdfFont(doc, 'bold');
                    doc.setFontSize(Math.max(2.5, Math.min(6, cellInPoints * 0.35)));
                    doc.setTextColor(37, 99, 235);
                    doc.text(String(numbers[`${col}:${row}`]), px + cell * 0.08, py + cell * 0.28);
                }

                if (answers) {
                    const text = cleanPdfText(this.answerText(row, col) || value, '').toUpperCase();

                    if (!text) {
                        continue;
                    }

                    setPdfFont(doc, 'bold');
                    doc.setTextColor(0, 0, 0);
                    const maxFont = text.length > 1
                        ? Math.max(2.5, Math.min(10, cellInPoints * 0.55))
                        : Math.max(3, Math.min(14, cellInPoints * 0.75));
                    const minFont = Math.max(2, cellInPoints * 0.3);
                    let fontSize = maxFont;
                    doc.setFontSize(fontSize);

                    while (fontSize > minFont && doc.getTextWidth(text) > cell * 0.85) {
                        fontSize -= 0.5;
                        doc.setFontSize(fontSize);
                    }

                    doc.text(text, px + cell / 2, py + cell / 2 + cell * 0.15, { align: 'center' });
                }
            }
        }
        doc.setTextColor(0, 0, 0);
    },
    print() {
        window.print();
    },
});

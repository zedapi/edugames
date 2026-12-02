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

const PDF_MM_PER_PT = 25.4 / 72;
const FRACTION_OPERATIONS = ['addition', 'subtraction', 'multiplication', 'division'];

window.worksheetMaterial = (config = {}) => ({
    mode: config.mode || 'create',
    routes: config.routes || {},
    labels: config.labels || {},
    operationOptions: Array.isArray(config.operationOptions) ? config.operationOptions : [],
    digitLimits: {
        default: Number(config.digitLimits?.default || 3),
        fraction: Number(config.digitLimits?.fraction || 2),
    },
    digitsBeforeFraction: null,
    data: null,
    saved: config.savedMaterial || null,
    showAnswers: false,
    pdfModalOpen: false,
    pdfAnswersIncluded: true,
    pdfBusy: false,
    busy: false,
    redirecting: false,
    answerInputs: {},
    answerParts: {},
    answerStates: {},
    answerCheckTimers: {},
    form: {
        operations: [],
        first_digits: Number(config.savedMaterial?.payload?.data?.config?.first_digits || 2),
        second_digits: Number(config.savedMaterial?.payload?.data?.config?.second_digits || 2),
        problem_count: Number(config.savedMaterial?.payload?.data?.config?.problem_count || 12),
    },
    init() {
        this.form.operations = this.normalizeOperations(
            config.savedMaterial?.payload?.data?.config?.operations
            || config.savedMaterial?.payload?.data?.config?.operation
            || ['addition'],
        );
        this.setData(config.savedMaterial?.payload?.data || null);

        this.$watch('showAnswers', (enabled) => {
            if (enabled) {
                this.clearAnswerCheckTimers();
            }
        });
    },
    safeLabel(value, fallback) {
        return typeof value === 'string' && value !== '' && !value.startsWith('materials.')
            ? value
            : fallback;
    },
    enterAnswerLabel() {
        return this.safeLabel(this.labels.enterAnswer, 'Answer');
    },
    numeratorLabel() {
        return this.safeLabel(this.labels.numerator, 'Numerator');
    },
    denominatorLabel() {
        return this.safeLabel(this.labels.denominator, 'Denominator');
    },
    generatingLabel() {
        return this.safeLabel(this.labels.generating, 'Creating...');
    },
    fractionMode() {
        return this.normalizeOperations(this.form.operations).includes('fraction');
    },
    digitLimit() {
        const limit = this.fractionMode() ? this.digitLimits.fraction : this.digitLimits.default;

        return Math.max(1, Number(limit || 1));
    },
    digitsLabel() {
        return this.safeLabel(this.fractionMode() ? this.labels.denominatorDigits : this.labels.digits, 'Digits');
    },
    preparingPdfLabel() {
        return this.safeLabel(this.labels.preparingPdf, 'Preparing PDF. Please wait...');
    },
    normalizeOperations(value) {
        const allowed = new Set((this.operationOptions.length ? this.operationOptions : [
            { key: 'addition' },
            { key: 'subtraction' },
            { key: 'multiplication' },
            { key: 'division' },
            { key: 'compare' },
            { key: 'fraction' },
        ]).map((item) => item.key));
        const items = Array.isArray(value) ? value : [value];
        const normalized = items
            .map((item) => String(item || ''))
            .filter((item, index, list) => item !== '' && allowed.has(item) && list.indexOf(item) === index);

        return normalized.length ? normalized : ['addition'];
    },
    toggleOperation(operation) {
        const key = String(operation || '');
        const selected = this.normalizeOperations(this.form.operations);

        if (!key) {
            return;
        }

        const fractionSelected = selected.includes('fraction');

        if (selected.includes(key)) {
            if (key === 'fraction') {
                this.form.operations = selected.filter((item) => item !== 'fraction');
                this.restoreDigits();
                return;
            }

            const remaining = selected.filter((item) => item !== key);
            const arithmetic = remaining.filter((item) => FRACTION_OPERATIONS.includes(item));

            if (remaining.length === 0 || (fractionSelected && arithmetic.length === 0)) {
                return;
            }

            this.form.operations = remaining;
            return;
        }

        if (key === 'fraction') {
            const arithmetic = selected.filter((item) => FRACTION_OPERATIONS.includes(item));

            this.form.operations = ['fraction', ...(arithmetic.length ? arithmetic : ['addition'])];
            this.narrowDigitsToFractions();
            return;
        }

        if (key === 'compare' && fractionSelected) {
            this.form.operations = [...selected.filter((item) => item !== 'fraction'), key];
            this.restoreDigits();
            return;
        }

        this.form.operations = [...selected, key];
    },
    narrowDigitsToFractions() {
        this.digitsBeforeFraction = {
            first: Number(this.form.first_digits || 2),
            second: Number(this.form.second_digits || 2),
        };
        this.form.first_digits = 1;
        this.form.second_digits = 1;
    },
    restoreDigits() {
        if (!this.digitsBeforeFraction) {
            return;
        }

        this.form.first_digits = this.digitsBeforeFraction.first;
        this.form.second_digits = this.digitsBeforeFraction.second;
        this.digitsBeforeFraction = null;
    },
    clampedDigits(value) {
        return Math.max(1, Math.min(this.digitLimit(), Number(value || 1)));
    },
    isOperationSelected(operation) {
        return this.normalizeOperations(this.form.operations).includes(String(operation || ''));
    },
    primaryOperation() {
        return this.normalizeOperations(this.form.operations)[0] || 'addition';
    },
    setData(data) {
        this.clearAnswerCheckTimers();
        this.data = this.normalizeWorksheetData(data);
        this.answerInputs = {};
        this.answerParts = {};
        this.answerStates = {};
        this.showAnswers = false;

        if (this.data?.config?.operations || this.data?.config?.operation) {
            this.form.operations = this.normalizeOperations(this.data.config.operations || this.data.config.operation);
        }
    },
    normalizeWorksheetData(data) {
        if (!data || typeof data !== 'object') {
            return null;
        }

        const normalized = JSON.parse(JSON.stringify(data));
        const sourceProblems = Array.isArray(normalized.problems) ? normalized.problems : [];
        normalized.problems = sourceProblems.map((problem, index) => this.normalizeProblem(problem, index));
        normalized.config ||= {};
        normalized.config.operations = this.normalizeOperations(normalized.config.operations || normalized.config.operation || this.form.operations);
        normalized.config.operation = normalized.config.operations[0] || 'addition';
        normalized.metadata ||= {};
        normalized.metadata.operations = this.normalizeOperations(normalized.metadata.operations || normalized.metadata.operation || normalized.config.operations);
        if (!normalized.metadata.operation) {
            normalized.metadata.operation = normalized.metadata.operations.length === 1 ? normalized.metadata.operations[0] : 'mixed';
        }

        return normalized;
    },
    normalizeProblem(problem, index) {
        const operation = problem?.operation || this.operationFromOperator(problem?.operator);
        const normalized = {
            number: Number(problem?.number || index + 1),
            a: operation === 'fraction' ? String(problem?.a || '0') : Number(problem?.a || 0),
            b: operation === 'fraction' ? String(problem?.b || '0') : Number(problem?.b || 0),
            operation,
            operator: problem?.operator || this.operatorSymbol(operation || this.primaryOperation()),
            fractions: problem?.fractions || null,
        };

        const computedAnswer = this.calculateAnswer(normalized);
        const answer = problem?.answer ?? computedAnswer;

        return {
            ...normalized,
            answer: String(answer),
            answer_length: Math.max(1, Number(problem?.answer_length || String(answer).length)),
        };
    },
    clearAnswerCheckTimers() {
        Object.values(this.answerCheckTimers).forEach((timerId) => window.clearTimeout(timerId));
        this.answerCheckTimers = {};
    },
    operationFromOperator(operator) {
        const value = String(operator || '').trim();

        return {
            '-': 'subtraction',
            '*': 'multiplication',
            'x': 'multiplication',
            'X': 'multiplication',
            '×': 'multiplication',
            '/': 'division',
            '÷': 'division',
            '+': 'addition',
            '?': 'compare',
            '<=>': 'compare',
        }[value] || this.primaryOperation();
    },
    operatorSymbol(operation) {
        return {
            subtraction: '-',
            multiplication: '×',
            division: '÷',
            compare: '?',
            fraction: '+',
            addition: '+',
        }[String(operation || '')] || '+';
    },
    calculateAnswer(problem) {
        const a = Number(problem?.a || 0);
        const b = Number(problem?.b || 0);
        const operation = String(problem?.operation || this.operationFromOperator(problem?.operator));

        if (operation === 'fraction') {
            return this.formatFraction(this.fractionFor(problem, 'answer'));
        }

        if (operation === 'compare') {
            if (a < b) return '<';
            if (a > b) return '>';

            return '=';
        }

        if (operation === 'subtraction') {
            return a - b;
        }

        if (operation === 'multiplication') {
            return a * b;
        }

        if (operation === 'division') {
            return b === 0 ? 0 : Math.trunc(a / b);
        }

        return a + b;
    },
    gcd(a, b) {
        let x = Math.abs(Number(a || 0));
        let y = Math.abs(Number(b || 0));

        while (y !== 0) {
            [x, y] = [y, x % y];
        }

        return Math.max(1, x);
    },
    reduceFraction(fraction) {
        if (!fraction) return null;

        const numerator = Number(fraction.numerator);
        const denominator = Number(fraction.denominator);

        if (!Number.isInteger(numerator) || !Number.isInteger(denominator) || denominator <= 0) {
            return null;
        }

        const divisor = this.gcd(numerator, denominator);

        return {
            numerator: numerator / divisor,
            denominator: denominator / divisor,
        };
    },
    parseFractionInput(value) {
        const text = String(value || '').replace(/\s+/g, '');
        const match = text.match(/^(-?\d+)(?:\/(\d+))?$/);

        if (!match) return null;

        const denominator = Number(match[2] || 1);

        if (!Number.isInteger(denominator) || denominator <= 0) return null;

        return this.reduceFraction({
            numerator: Number(match[1]),
            denominator,
        });
    },
    formatFraction(fraction) {
        const reduced = this.reduceFraction(fraction);

        if (!reduced) return '';

        return reduced.denominator === 1
            ? String(reduced.numerator)
            : `${reduced.numerator}/${reduced.denominator}`;
    },
    sameFraction(left, right) {
        const normalizedLeft = this.reduceFraction(left);
        const normalizedRight = this.reduceFraction(right);

        return Boolean(normalizedLeft && normalizedRight)
            && normalizedLeft.numerator === normalizedRight.numerator
            && normalizedLeft.denominator === normalizedRight.denominator;
    },
    fractionFor(problem, side) {
        const structured = problem?.fractions?.[side];

        if (structured) {
            return this.reduceFraction(structured);
        }

        if (side === 'left') return this.parseFractionInput(problem?.a);
        if (side === 'right') return this.parseFractionInput(problem?.b);

        return this.parseFractionInput(problem?.answer);
    },
    fractionPart(problem, side, part) {
        return this.fractionFor(problem, side)?.[part] ?? '';
    },
    hasProblems() {
        return this.problemCount() > 0;
    },
    problemCount() {
        return Array.isArray(this.data?.problems) ? this.data.problems.length : 0;
    },
    maxDigits(problems = this.data?.problems || []) {
        if (!Array.isArray(problems) || problems.length === 0) {
            return Math.max(Number(this.form.first_digits || 2), Number(this.form.second_digits || 2)) + 1;
        }

        return problems.reduce((maxDigits, problem) => Math.max(maxDigits, this.problemDigits(problem)), 1);
    },
    problemDigits(problem) {
        if (String(problem?.operation) === 'fraction') {
            return Math.max(
                this.fractionDigits(this.fractionFor(problem, 'left')),
                this.fractionDigits(this.fractionFor(problem, 'right')),
                this.fractionDigits(this.fractionFor(problem, 'answer')),
            );
        }

        return Math.max(
            String(problem.a || '').length,
            String(problem.b || '').length,
            problem.operation === 'compare' ? 1 : this.problemAnswer(problem).length,
        );
    },
    fractionDigits(fraction) {
        const reduced = this.reduceFraction(fraction);

        if (!reduced) {
            return 1;
        }

        return Math.max(
            String(reduced.numerator).replace('-', '').length,
            String(reduced.denominator).length,
        );
    },
    fractionAnswerWidth(problems = this.data?.problems || []) {
        const digits = (Array.isArray(problems) ? problems : [])
            .filter((problem) => String(problem?.operation) === 'fraction')
            .reduce((widest, problem) => Math.max(widest, this.fractionDigits(this.fractionFor(problem, 'answer'))), 2);

        return Math.max(3, Math.min(7, digits + 1));
    },
    fractionExpressionDemand(problems = this.data?.problems || []) {
        const fractions = (Array.isArray(problems) ? problems : [])
            .filter((problem) => String(problem?.operation) === 'fraction');

        if (fractions.length === 0) {
            return 0;
        }

        const operand = fractions.reduce((widest, problem) => Math.max(
            widest,
            this.fractionDigits(this.fractionFor(problem, 'left')),
            this.fractionDigits(this.fractionFor(problem, 'right')),
        ), 1);
        const characters = ((operand + 0.6) * 2) + this.fractionAnswerWidth(problems) + 2.4;

        return Math.round(characters * 0.62 * 100) / 100;
    },
    preferredColumns(count = this.problemCount() || this.form.problem_count || 12) {
        const safeCount = Math.max(1, Number(count || 1));

        if (safeCount <= 2) return safeCount;
        if (safeCount <= 6) return 3;
        if (safeCount <= 20) return 4;

        return 5;
    },
    a4Layout(count = this.problemCount() || this.form.problem_count || 12) {
        const safeCount = Math.max(1, Number(count || 12));
        const cols = this.preferredColumns(safeCount);
        const rows = Math.ceil(safeCount / cols);
        const maxDigits = this.maxDigits();
        const font = Math.max(18, Math.min(30, 34 - (maxDigits * 2) - (Math.max(0, rows - 3) * 2)));
        const gap = Math.max(10, Math.min(20, 22 - (rows * 2)));
        const problemHeight = Math.max(86, Math.min(148, 160 - (rows * 12) - (maxDigits * 3)));
        const answerWidth = Math.max(4, Math.min(12, maxDigits + 2));

        return {
            cols,
            tracks: cols * 3,
            span: 3,
            fractionSpan: Math.max(3, cols),
            rows,
            font,
            gap,
            problemHeight,
            answerWidth,
            fractionAnswerWidth: this.fractionAnswerWidth(),
            fractionDemand: this.fractionExpressionDemand(),
        };
    },
    a4GridStyle() {
        const layout = this.a4Layout();

        return `--worksheet-cols:${layout.tracks};--worksheet-span:${layout.span};--worksheet-fraction-span:${layout.fractionSpan};--worksheet-font:${layout.font}px;--worksheet-gap:${layout.gap}px;--worksheet-problem-height:${layout.problemHeight}px;--worksheet-answer-width:${layout.answerWidth};--worksheet-fraction-answer-width:${layout.fractionAnswerWidth};--worksheet-fraction-demand:${layout.fractionDemand};`;
    },
    async persist(redirect = false, { toastOnSuccess = true } = {}) {
        const payload = await jsonFetch(this.routes.save, {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                item_type: 'worksheet',
                saved_uuid: this.saved?.uuid || null,
                title: this.labels.worksheet,
                payload: { version: 1, data: this.data },
            }),
        });

        this.saved = payload.data;

        if (toastOnSuccess) toast('success', payload.message);
        if (redirect && payload.view_url) window.location.assign(payload.view_url);

        return payload;
    },
    async generate(redirect = false) {
        if (this.busy || this.redirecting) return;
        this.busy = true;

        try {
            const payload = await jsonFetch(this.routes.generate, {
                method: 'POST',
                headers: jsonHeaders(),
                body: JSON.stringify({
                    ...this.form,
                    first_digits: this.clampedDigits(this.form.first_digits),
                    second_digits: this.clampedDigits(this.form.second_digits),
                    operation: this.primaryOperation(),
                    operations: this.normalizeOperations(this.form.operations),
                    save_generated: Boolean(redirect || this.mode === 'create'),
                }),
            });

            if (redirect || this.mode === 'create') {
                if (!payload.view_url) {
                    throw new Error(this.labels.redirectMissing || 'Redirect URL missing');
                }

                this.redirecting = true;
                window.location.assign(payload.view_url);
                return;
            }

            this.setData(payload.data);
            if (payload.saved) this.saved = payload.saved;
            toast('success', payload.message);
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.busy = false;
        }
    },
    async save(redirect = false) {
        if (!this.data || this.busy) return;
        this.busy = true;

        try {
            await this.persist(redirect);
        } catch (error) {
            toast('danger', error.message);
        } finally {
            this.busy = false;
        }
    },
    async destroy() {
        if (this.busy) return;
        if (!this.saved?.uuid || !confirm(this.labels.confirmDelete)) return;

        await jsonFetch(this.routes.destroy.replace('__UUID__', this.saved.uuid), {
            method: 'DELETE',
            headers: jsonHeaders(),
        });

        window.location.assign(this.routes.savedIndex);
    },
    problemAnswer(problem) {
        if (problem?.answer !== undefined && problem?.answer !== null && String(problem.answer).trim() !== '') {
            return String(problem.answer).trim();
        }

        return String(this.calculateAnswer(problem));
    },
    problemAnswerLength(problem) {
        return Math.max(1, Number(problem?.answer_length || this.problemAnswer(problem).length));
    },
    problemInputValue(number) {
        return this.answerInputs[String(number)] || '';
    },
    sanitizeNumericInput(value, maxLength = 10) {
        const normalized = String(value || '')
            .replace(/[\u2212\u2013\u2014]/g, '-')
            .replace(/\s+/g, '');
        const sign = normalized.startsWith('-') ? '-' : '';
        const digits = normalized.replace(/\D/g, '').slice(0, Math.max(0, maxLength - sign.length));

        return digits ? `${sign}${digits}` : '';
    },
    sanitizeProblemInput(problem, value) {
        if (String(problem?.operation) === 'compare') {
            const symbol = String(value || '').replace(/\s+/g, '').slice(0, 1);

            return ['<', '>', '='].includes(symbol) ? symbol : '';
        }

        return this.sanitizeNumericInput(value, this.problemAnswerLength(problem));
    },
    shouldCheckAnswer(problem, value, force = false) {
        if (!value) {
            return false;
        }

        if (force) {
            return true;
        }

        if (String(problem?.operation) === 'fraction') {
            const parts = this.answerParts[String(problem?.number)];

            return Boolean(parts) && /\d/.test(parts.numerator || '') && /\d/.test(parts.denominator || '');
        }

        return String(value).length >= this.problemAnswerLength(problem);
    },
    fractionInputValue(number, part) {
        return this.answerParts[String(number)]?.[part] || '';
    },
    fractionPartLength(problem, part) {
        const digits = String(this.fractionPart(problem, 'answer', part) ?? '').replace('-', '').length;

        return Math.max(2, digits + (part === 'numerator' ? 1 : 0));
    },
    fractionAnswerStacks(problem) {
        return Number(this.fractionPart(problem, 'answer', 'denominator')) > 1;
    },
    sanitizeFractionPart(value, part, maxLength) {
        const normalized = String(value || '').replace(/[−–—]/g, '-').replace(/\s+/g, '');
        const sign = part === 'numerator' && normalized.startsWith('-') ? '-' : '';
        const digits = normalized.slice(sign.length).replace(/\D/g, '');

        return `${sign}${digits}`.slice(0, Math.max(1, maxLength));
    },
    updateFractionPart(problem, part, event) {
        const parts = { numerator: '', denominator: '', ...(this.answerParts[String(problem.number)] || {}) };
        const raw = String(event.target.value || '');
        const slashIndex = part === 'numerator' ? raw.indexOf('/') : -1;

        if (slashIndex === -1) {
            parts[part] = this.sanitizeFractionPart(raw, part, this.fractionPartLength(problem, part));
        } else {
            parts.numerator = this.sanitizeFractionPart(raw.slice(0, slashIndex), 'numerator', this.fractionPartLength(problem, 'numerator'));
            parts.denominator = this.sanitizeFractionPart(raw.slice(slashIndex + 1), 'denominator', this.fractionPartLength(problem, 'denominator')) || parts.denominator;
            event.target.closest('.worksheet-fraction-entry')?.querySelector('.worksheet-fraction-input--denominator')?.focus();
        }

        event.target.value = parts[part];
        this.setFractionParts(problem, parts);
    },
    setFractionParts(problem, parts) {
        const key = String(problem.number);
        const numerator = parts.numerator || '';
        const denominator = parts.denominator || '';

        if (numerator === '' && denominator === '') {
            window.clearTimeout(this.answerCheckTimers[key]);
            delete this.answerCheckTimers[key];
            delete this.answerParts[key];
            delete this.answerInputs[key];
            delete this.answerStates[key];

            return;
        }

        this.answerParts[key] = { numerator, denominator };
        this.answerInputs[key] = denominator === '' ? numerator : `${numerator}/${denominator}`;

        this.queueAnswerCheck(problem);
    },
    handleFractionBlur(problem, event) {
        const entry = event.target.closest('.worksheet-fraction-entry');

        if (entry && event.relatedTarget && entry.contains(event.relatedTarget)) {
            return;
        }

        this.handleProblemBlur(problem);
    },
    updateProblemAnswer(problem, event) {
        const key = String(problem.number);
        const value = this.sanitizeProblemInput(problem, event.target.value);

        if (!value) {
            delete this.answerInputs[key];
            delete this.answerStates[key];
            event.target.value = '';
            return;
        }

        this.answerInputs[key] = value;
        this.answerStates[key] = this.shouldCheckAnswer(problem, value) ? 'checking' : 'typing';
        event.target.value = value;

        this.queueAnswerCheck(problem);
    },
    handleProblemBlur(problem) {
        const key = String(problem.number);
        const value = this.problemInputValue(problem.number);

        if (!value) {
            delete this.answerStates[key];
            return;
        }

        this.queueAnswerCheck(problem, { force: true });
    },
    queueAnswerCheck(problem, { force = false } = {}) {
        const key = String(problem.number);
        const value = this.problemInputValue(problem.number);

        window.clearTimeout(this.answerCheckTimers[key]);
        delete this.answerCheckTimers[key];

        if (!value) {
            delete this.answerStates[key];
            return;
        }

        if (!this.shouldCheckAnswer(problem, value, force)) {
            this.answerStates[key] = 'typing';
            return;
        }

        this.answerStates[key] = 'checking';
        this.answerCheckTimers[key] = window.setTimeout(() => {
            delete this.answerCheckTimers[key];
            this.evaluateAnswer(problem, { force });
        }, force ? 0 : 280);
    },
    evaluateAnswer(problem, { force = false } = {}) {
        const key = String(problem.number);
        const value = this.problemInputValue(problem.number);

        if (!value) {
            delete this.answerStates[key];
            return;
        }

        if (!this.shouldCheckAnswer(problem, value, force)) {
            this.answerStates[key] = 'typing';
            return;
        }

        this.answerStates[key] = String(problem?.operation) === 'fraction'
            ? (this.sameFraction(this.parseFractionInput(value), this.fractionFor(problem, 'answer')) ? 'correct' : 'incorrect')
            : (this.problemAnswer(problem) === value ? 'correct' : 'incorrect');
    },
    answerFeedback(number) {
        const state = this.answerStates[String(number)] || '';

        if (state === 'checking') return this.safeLabel(this.labels.checking, 'Checking');
        if (state === 'correct') return this.safeLabel(this.labels.correct, 'Correct');
        if (state === 'incorrect') return this.safeLabel(this.labels.incorrect, 'Incorrect');

        return '';
    },
    answerFeedbackClass(number) {
        const state = this.answerStates[String(number)] || '';

        return {
            'is-checking': state === 'checking',
            'is-correct': state === 'correct',
            'is-incorrect': state === 'incorrect',
        };
    },
    problemCardClass(problem) {
        const state = this.answerStates[String(problem?.number)] || '';

        return {
            'is-checking': state === 'checking',
            'is-correct': state === 'correct',
            'is-incorrect': state === 'incorrect',
            'worksheet-problem--fraction': String(problem?.operation || '') === 'fraction',
        };
    },
    openPdfModal() {
        if (!this.data) return;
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
    async downloadPdf(withAnswers = true) {
        if (!this.data || this.pdfBusy) return;

        this.pdfBusy = true;

        try {
            await ensurePdfSupport();
            await new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
            const doc = await createPdfDoc({ orientation: 'portrait', unit: 'mm', format: 'a4' });
            this.drawPdf(doc, Boolean(withAnswers));
            doc.save(`EduGames-worksheet-${safeFilename(this.labels.worksheet, 'worksheet')}.pdf`);
        } catch (error) {
            toast('danger', error.message || 'PDF export failed');
        } finally {
            this.pdfBusy = false;
        }
    },
    pdfProblemLayout(count = this.problemCount()) {
        const safeCount = Math.max(1, Number(count || 1));
        const cols = this.preferredColumns(Math.min(safeCount, 25));
        const rows = Math.min(5, Math.ceil(safeCount / cols));
        const maxDigits = this.maxDigits();
        const font = Math.max(12, Math.min(19, 19 - (Math.max(0, maxDigits - 2) * 0.8) - (Math.max(0, rows - 3) * 0.7)));
        const gapX = cols >= 5 ? 4 : 6;
        const gapY = rows >= 5 ? 6 : rows === 4 ? 8 : 10;

        return {
            cols,
            rows,
            font,
            gapX,
            gapY,
            pageCapacity: cols * 5,
        };
    },
    drawPdf(doc, answers) {
        const problems = this.data?.problems || [];
        const title = cleanPdfText(this.data?.metadata?.topic, this.labels.worksheet);
        const layout = this.pdfProblemLayout(problems.length || this.form.problem_count || 12);
        const perPage = layout.pageCapacity;
        const questionPages = Math.max(1, Math.ceil(problems.length / perPage));
        const answerPages = answers ? Math.max(1, Math.ceil(problems.length / perPage)) : 0;

        for (let pageIndex = 0; pageIndex < questionPages; pageIndex += 1) {
            if (pageIndex > 0) {
                doc.addPage();
            }

            const startY = this.drawWorksheetPdfHeader(doc, title, true);
            const slice = problems.slice(pageIndex * perPage, (pageIndex + 1) * perPage);
            this.drawWorksheetPdfProblems(doc, slice, {
                pageWidth: doc.internal.pageSize.getWidth(),
                pageHeight: doc.internal.pageSize.getHeight(),
                margin: 16,
                startY,
            });
        }

        if (answers) {
            for (let pageIndex = 0; pageIndex < answerPages; pageIndex += 1) {
                doc.addPage();
                const startY = this.drawWorksheetPdfHeader(doc, `${title} - ${this.labels.answerKey || this.labels.answers}`, false);
                const slice = problems.slice(pageIndex * perPage, (pageIndex + 1) * perPage);
                this.drawWorksheetPdfAnswers(doc, slice, {
                    pageWidth: doc.internal.pageSize.getWidth(),
                    pageHeight: doc.internal.pageSize.getHeight(),
                    margin: 16,
                    startY,
                });
            }
        }

        appendPdfFooters(doc, this.labels.footer, { margin: 16, showPageNumbers: true });
    },
    drawWorksheetPdfHeader(doc, title, showInfo = true) {
        const pageWidth = doc.internal.pageSize.getWidth();
        const pageHeight = doc.internal.pageSize.getHeight();
        const margin = 16;

        drawPdfSheetFrame(doc, pageWidth, pageHeight, { margin });
        setPdfFont(doc, 'bold');
        const titleLayout = drawPdfCenteredTitle(doc, title, pageWidth / 2, 17, pageWidth - (margin * 2), {
            maxFont: 16,
            minFont: 10,
            maxLines: 2,
            fallback: this.labels.worksheet,
        });

        if (!showInfo) {
            return titleLayout.endY + 12;
        }

        setPdfFont(doc, 'normal');
        doc.setFontSize(11);
        doc.setTextColor(17, 24, 39);
        const infoY = titleLayout.endY + 8;
        doc.text(`${this.labels.studentName}:`, pageWidth / 2 - 60, infoY);
        doc.line(pageWidth / 2 - 45, infoY, pageWidth / 2 - 5, infoY);
        doc.text(`${this.labels.date}:`, pageWidth / 2 + 8, infoY);
        doc.line(pageWidth / 2 + 24, infoY, pageWidth / 2 + 64, infoY);
        doc.setTextColor(0, 0, 0);

        return infoY + 10;
    },
    drawWorksheetPdfProblems(doc, problems, opts) {
        const { pageWidth, pageHeight, margin, startY } = opts;
        const layout = this.pdfProblemLayout(problems.length);
        const rows = Math.max(1, Math.ceil(Math.max(1, problems.length) / layout.cols));
        const cellWidth = (pageWidth - (margin * 2) - (layout.gapX * (layout.cols - 1))) / layout.cols;
        const availableHeight = Math.max(80, pageHeight - startY - 22);
        const digits = Math.max(2, this.maxDigits(problems));
        const widthCap = (cellWidth - Math.max(8, cellWidth * 0.18) - 3) / Math.max(0.5, digits * 0.556 * PDF_MM_PER_PT);
        let font = Math.max(12, Math.min(layout.font, widthCap, (availableHeight / rows) * 0.34));
        let cellHeight = this.pdfProblemContentHeight(problems, font);

        while (font > 11 && (cellHeight * rows) + (3 * (rows - 1)) > availableHeight) {
            font -= 0.5;
            cellHeight = this.pdfProblemContentHeight(problems, font);
        }

        const pitch = rows > 1
            ? Math.max(cellHeight + 3, Math.min(cellHeight * 2.6, (availableHeight - cellHeight) / (rows - 1)))
            : 0;

        problems.forEach((problem, index) => {
            const col = index % layout.cols;
            const row = Math.floor(index / layout.cols);
            const x = margin + (col * (cellWidth + layout.gapX));
            const y = startY + (row * pitch);

            this.drawPdfProblem(doc, problem, x, y, cellWidth, cellHeight, font, false);
        });
    },
    drawWorksheetPdfAnswers(doc, problems, opts) {
        const { pageWidth, pageHeight, margin, startY } = opts;
        const cols = problems.length <= 12 ? 4 : 5;
        const rows = Math.ceil(Math.max(1, problems.length) / cols);
        const cellWidth = (pageWidth - (margin * 2)) / cols;
        const stacked = problems.some((problem) => String(problem?.operation) === 'fraction');
        const available = pageHeight - startY - 22;
        const cellHeight = stacked
            ? Math.max(13, Math.min(21, available / rows))
            : Math.max(9, Math.min(14, available / rows));
        const labelFont = 11;
        const indent = 11;
        const slotWidth = Math.max(8, cellWidth - indent - 4);

        problems.forEach((problem, index) => {
            const col = index % cols;
            const row = Math.floor(index / cols);
            const x = margin + (col * cellWidth);
            const y = startY + (row * cellHeight);

            setPdfFont(doc, 'normal');
            doc.setFontSize(labelFont);
            doc.setTextColor(47, 107, 255);
            doc.text(`${problem.number})`, x, y);

            setPdfFont(doc, 'bold');
            doc.setTextColor(17, 24, 39);

            if (String(problem?.operation) === 'fraction') {
                const answer = this.fractionFor(problem, 'answer');
                const glyphs = this.pdfFractionGlyphs(this.fractionDigits(answer));
                const font = Math.max(9, Math.min(labelFont + 1, slotWidth / (glyphs * PDF_MM_PER_PT)));
                const stackWidth = Math.min(slotWidth, glyphs * font * PDF_MM_PER_PT);

                doc.setDrawColor(17, 24, 39);
                doc.setLineWidth(0.3);
                this.drawPdfFraction(doc, answer, x + indent + (stackWidth / 2), y, stackWidth, font);
                return;
            }

            doc.setFontSize(labelFont);
            doc.text(this.problemAnswer(problem), x + indent, y);
        });

        doc.setTextColor(0, 0, 0);
    },
    drawPdfProblem(doc, problem, x, y, w, h, font, answers) {
        if (problem.operation === 'compare') {
            this.drawPdfCompareProblem(doc, problem, x, y, w, h, font, answers);
            return;
        }

        if (problem.operation === 'fraction') {
            this.drawPdfFractionProblem(doc, problem, x, y, w, h, font, answers);
            return;
        }

        const numberFont = this.pdfIndexFont(font);
        const answer = this.problemAnswer(problem);
        const right = x + w - 3;
        const digits = Math.max(String(problem.a ?? '').length, String(problem.b ?? '').length);
        const operandWidth = digits * 0.556 * font * PDF_MM_PER_PT;
        const leftInset = Math.max(x + 3, right - operandWidth - (font * PDF_MM_PER_PT * 0.72));
        const ruleStart = Math.max(x + 1.5, leftInset - 2.5);
        const topY = y + font * 0.44;
        const numberStep = font * 0.62;
        const bottomY = topY + numberStep;
        const operatorY = topY + (numberStep * 0.5);
        const lineY = bottomY + (font * 0.1);
        const answerLineY = lineY + Math.max(3.8, font * 0.56);
        const answerY = lineY + Math.max(4.1, font * 0.62);

        setPdfFont(doc, 'normal');
        doc.setFontSize(numberFont);
        doc.setTextColor(47, 107, 255);
        doc.text(`${problem.number})`, x, y + 4.5);

        setPdfFont(doc, 'bold');
        doc.setFontSize(font);
        doc.setTextColor(17, 24, 39);
        doc.text(String(problem.a), right, topY, { align: 'right' });
        doc.text(String(problem.b), right, bottomY, { align: 'right' });

        doc.setTextColor(47, 107, 255);
        doc.text(String(problem.operator), leftInset, operatorY, { align: 'center' });

        doc.setDrawColor(17, 24, 39);
        doc.setLineWidth(0.3);
        doc.line(ruleStart, lineY, right, lineY);

        if (answers) {
            setPdfFont(doc, 'bold');
            doc.setFontSize(Math.max(10.5, font * 0.94));
            doc.setTextColor(3, 152, 85);
            doc.text(answer, right, answerY, { align: 'right' });
        } else {
            doc.setDrawColor(148, 163, 184);
            doc.line(ruleStart + 2, answerLineY, right, answerLineY);
        }

        doc.setTextColor(0, 0, 0);
    },
    drawPdfFractionProblem(doc, problem, x, y, w, h, font, answers) {
        const numberFont = this.pdfIndexFont(font);
        const left = x + 1;
        const right = x + w - 3;
        const available = right - left;
        const symbolWidth = font * PDF_MM_PER_PT * 0.62;
        const gap = Math.max(1.5, Math.min(3.2, available * 0.06));
        const fractionWidth = Math.max(5, Math.min(11, (available - (gap * 4) - (symbolWidth * 2)) * 0.38));
        const operandDigits = Math.max(
            this.fractionDigits(this.fractionFor(problem, 'left')),
            this.fractionDigits(this.fractionFor(problem, 'right')),
        );
        const fractionFont = Math.max(9, Math.min(font * 0.96, fractionWidth / (this.pdfFractionGlyphs(operandDigits) * PDF_MM_PER_PT)));
        const barY = y + Math.max(11, font * PDF_MM_PER_PT * 2.6);
        const symbolY = barY + (font * PDF_MM_PER_PT * 0.35);
        const leftCenter = left + (fractionWidth / 2);
        const operatorX = leftCenter + (fractionWidth / 2) + gap;
        const rightCenter = operatorX + gap + (fractionWidth / 2);
        const equalsX = rightCenter + (fractionWidth / 2) + gap;
        const answerStartX = equalsX + gap;
        const answerEndX = right;

        setPdfFont(doc, 'normal');
        doc.setFontSize(numberFont);
        doc.setTextColor(47, 107, 255);
        doc.text(`${problem.number})`, x, y + 4.5);

        setPdfFont(doc, 'bold');
        doc.setTextColor(17, 24, 39);
        doc.setDrawColor(17, 24, 39);
        doc.setLineWidth(0.3);
        this.drawPdfFraction(doc, this.fractionFor(problem, 'left'), leftCenter, barY, fractionWidth, fractionFont);
        this.drawPdfFraction(doc, this.fractionFor(problem, 'right'), rightCenter, barY, fractionWidth, fractionFont);

        doc.setFontSize(font);
        doc.setTextColor(47, 107, 255);
        doc.text(String(problem.operator), operatorX, symbolY, { align: 'center' });
        doc.setTextColor(17, 24, 39);
        doc.text('=', equalsX, symbolY, { align: 'center' });

        if (answers) {
            const answerWidth = Math.max(fractionWidth, answerEndX - answerStartX);
            const answerGlyphs = this.pdfFractionGlyphs(this.fractionDigits(this.fractionFor(problem, 'answer')));
            const answerFont = Math.max(9, Math.min(fractionFont, answerWidth / (answerGlyphs * PDF_MM_PER_PT)));

            doc.setTextColor(3, 152, 85);
            this.drawPdfFraction(doc, this.fractionFor(problem, 'answer'), answerStartX + ((answerEndX - answerStartX) / 2), barY, answerWidth, answerFont);
        } else {
            const slotWidth = answerEndX - answerStartX;
            const blankWidth = Math.max(fractionWidth, Math.min(slotWidth, fractionWidth * 1.4));
            const blankCenter = answerStartX + (slotWidth / 2);

            doc.setDrawColor(148, 163, 184);
            doc.line(blankCenter - (blankWidth / 2), barY, blankCenter + (blankWidth / 2), barY);
        }

        doc.setTextColor(0, 0, 0);
    },
    pdfProblemContentHeight(problems, font) {
        const kinds = new Set((Array.isArray(problems) ? problems : []).map((problem) => String(problem?.operation || 'addition')));
        const glyph = font * PDF_MM_PER_PT;
        const stacked = [...kinds].some((kind) => kind !== 'fraction' && kind !== 'compare');
        let height = 0;

        if (kinds.has('fraction')) {
            height = Math.max(height, Math.max(11, glyph * 2.6) + (glyph * 1.6));
        }

        if (kinds.has('compare')) {
            height = Math.max(height, Math.max(7.2, font * 0.98) + Math.max(2.4, font * 0.28) + 4);
        }

        if (stacked || kinds.size === 0) {
            height = Math.max(height, (font * 1.16) + Math.max(4.1, font * 0.62) + 3);
        }

        return Math.max(18, height);
    },
    pdfIndexFont(font) {
        return Math.max(9.5, Math.min(13, Number(font || 12) * 0.68));
    },
    pdfFractionGlyphs(digits) {
        return Math.max(1.3, (Math.max(1, Number(digits || 1)) * 0.556) + 0.18);
    },
    drawPdfFraction(doc, fraction, centerX, barY, width, fractionFont) {
        const reduced = this.reduceFraction(fraction);

        if (!reduced) {
            return;
        }

        const glyph = fractionFont * PDF_MM_PER_PT;
        const digits = Math.max(String(reduced.numerator).length, String(reduced.denominator).length);
        const halfWidth = Math.min(width, (digits * 0.556 * glyph) + (glyph * 0.5)) / 2;

        doc.setFontSize(fractionFont);

        if (reduced.denominator === 1) {
            doc.text(String(reduced.numerator), centerX, barY + (glyph * 0.35), { align: 'center' });
            return;
        }

        doc.text(String(reduced.numerator), centerX, barY - (glyph * 0.28), { align: 'center' });
        doc.line(centerX - halfWidth, barY, centerX + halfWidth, barY);
        doc.text(String(reduced.denominator), centerX, barY + (glyph * 1.02), { align: 'center' });
    },
    drawPdfCompareProblem(doc, problem, x, y, w, h, font, answers) {
        const digits = Math.max(String(problem.a).length, String(problem.b).length);
        const gap = Math.max(6, w * 0.18);
        const slot = Math.max(4, (w - gap - 4) / 2);
        const numberFont = Math.max(7.5, Math.min(font * 0.88, slot / (digits * 0.556 * PDF_MM_PER_PT)));
        const numberY = y + Math.max(7.2, font * 0.98);
        const blankY = numberY + Math.max(2.4, font * 0.28);
        const leftX = x + 2 + (slot / 2);
        const middleX = x + (w / 2);
        const rightX = x + w - 2 - (slot / 2);

        setPdfFont(doc, 'normal');
        doc.setFontSize(this.pdfIndexFont(font));
        doc.setTextColor(47, 107, 255);
        doc.text(`${problem.number})`, x, y + 4.5);

        setPdfFont(doc, 'bold');
        doc.setFontSize(numberFont);
        doc.setTextColor(17, 24, 39);
        doc.text(String(problem.a), leftX, numberY, { align: 'center' });
        doc.text(String(problem.b), rightX, numberY, { align: 'center' });

        if (answers) {
            doc.setTextColor(3, 152, 85);
            doc.text(this.problemAnswer(problem), middleX, numberY, { align: 'center' });
        } else {
            doc.setDrawColor(148, 163, 184);
            doc.setLineWidth(0.3);
            const blankHalf = Math.max(1.6, Math.min(3.5, (gap / 2) - 0.6));

            doc.line(middleX - blankHalf, blankY, middleX + blankHalf, blankY);
        }

        doc.setTextColor(0, 0, 0);
    },
    print() {
        window.print();
    },
});

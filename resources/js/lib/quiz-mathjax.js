import { assetUrl } from './asset-base.js';

let mathJaxScriptPromise = null;

const stateByElement = new WeakMap();

const getMathJaxScriptSrc = () => {
    const meta = document.querySelector('meta[name="quiz-mathjax-src"]');
    const src = typeof meta?.content === 'string' ? meta.content.trim() : '';

    return src || `${assetUrl('/assets/vendor/mathjax/MathJax.js')}?config=AM_CHTML-full`;
};

const getElementState = (element) => {
    const existing = stateByElement.get(element);

    if (existing) {
        return existing;
    }

    const initial = { seq: 0, attempts: 0, timer: 0 };
    stateByElement.set(element, initial);

    return initial;
};

const clearRetryTimer = (element) => {
    const state = stateByElement.get(element);

    if (!state?.timer) {
        return;
    }

    window.clearTimeout(state.timer);
    state.timer = 0;
};

const isV4PromiseReady = () => Boolean(
    window.MathJax
    && typeof window.MathJax.asciimath2chtmlPromise === 'function'
);

const isV4SyncReady = () => Boolean(
    window.MathJax
    && typeof window.MathJax.asciimath2chtml === 'function'
);

const isV2Ready = () => Boolean(
    window.MathJax
    && window.MathJax.Hub
    && typeof window.MathJax.Hub.Queue === 'function'
);

const isReady = () => isV4PromiseReady() || isV4SyncReady() || isV2Ready();

const ensureMathJaxLoaded = () => {
    if (isReady()) {
        return Promise.resolve(true);
    }

    if (mathJaxScriptPromise) {
        return mathJaxScriptPromise;
    }

    mathJaxScriptPromise = new Promise((resolve) => {
        const src = getMathJaxScriptSrc();

        if (src === '') {
            resolve(false);
            return;
        }

        const selector = `script[data-quiz-mathjax-loader="1"][src="${src}"]`;
        const existing = document.querySelector(selector);

        const finish = () => {
            window.setTimeout(() => resolve(isReady()), 0);
        };

        if (existing instanceof HTMLScriptElement) {
            if (existing.dataset.loaded === '1') {
                finish();
                return;
            }

            existing.addEventListener('load', () => {
                existing.dataset.loaded = '1';
                finish();
            }, { once: true });
            existing.addEventListener('error', () => resolve(false), { once: true });
            return;
        }

        const script = document.createElement('script');
        script.src = src;
        script.async = true;
        script.defer = true;
        script.dataset.quizMathjaxLoader = '1';
        script.addEventListener('load', () => {
            script.dataset.loaded = '1';
            finish();
        }, { once: true });
        script.addEventListener('error', () => resolve(false), { once: true });
        document.head.appendChild(script);
    });

    return mathJaxScriptPromise;
};

const normalizeAscii = (input) => String(input || '')
    .replace(/^`+/, '')
    .replace(/`+$/, '')
    .trim()
    .replace(/[\u00D7\u2715\u2716]/g, ' xx ')
    .replace(/[\u00F7]/g, '/')
    .replace(/\s{2,}/g, ' ');

const renderFallback = (element, expression) => {
    element.textContent = `\`${expression}\``;
};

const finalizeV4Render = (element, node, seq) => {
    const state = getElementState(element);

    if (state.seq !== seq) {
        return;
    }

    element.innerHTML = '';

    if (node) {
        element.appendChild(node);
    }

    if (window.MathJax?.startup?.document) {
        try {
            window.MathJax.startup.document.clear();
            window.MathJax.startup.document.updateDocument();
        } catch (_) {
            // Ignore MathJax document refresh issues.
        }
    }
};

const renderWithV4Promise = (element, expression, display, seq) => {
    if (!isV4PromiseReady()) {
        return false;
    }

    try {
        window.MathJax
            .asciimath2chtmlPromise(expression, { display: Boolean(display) })
            .then((node) => {
                finalizeV4Render(element, node, seq);
            })
            .catch(() => {});

        return true;
    } catch (_) {
        return false;
    }
};

const renderWithV4Sync = (element, expression, display, seq) => {
    if (!isV4SyncReady()) {
        return false;
    }

    try {
        const node = window.MathJax.asciimath2chtml(expression, {
            display: Boolean(display),
        });

        finalizeV4Render(element, node, seq);

        return true;
    } catch (_) {
        return false;
    }
};

const renderWithV2 = (element, expression, seq) => {
    if (!isV2Ready()) {
        return false;
    }

    try {
        element.textContent = `\`${expression}\``;
        window.MathJax.Hub.Queue(
            ['Typeset', window.MathJax.Hub, element],
            () => {
                const state = getElementState(element);

                if (state.seq !== seq) {
                    return;
                }

                const rendered = element.querySelector('.MathJax, .MathJax_CHTML, .mjx-chtml');

                if (rendered) {
                    return;
                }

                element.innerHTML = '';

                const fallback = document.createElement('span');
                fallback.className = 'qb-eq-fallback';
                fallback.textContent = `\`${expression}\``;

                const script = document.createElement('script');
                script.type = 'math/asciimath';
                script.text = expression;

                element.appendChild(fallback);
                element.appendChild(script);

                window.MathJax.Hub.Queue(
                    ['Typeset', window.MathJax.Hub, element],
                    () => {
                        const renderedMath = element.querySelector('.MathJax, .MathJax_CHTML, .mjx-chtml');

                        if (renderedMath && fallback.parentNode) {
                            fallback.parentNode.removeChild(fallback);
                        }
                    }
                );
            }
        );

        return true;
    } catch (_) {
        return false;
    }
};

const tryRender = (element, expression, display, seq) => {
    if (renderWithV4Promise(element, expression, display, seq)) {
        return true;
    }

    if (renderWithV4Sync(element, expression, display, seq)) {
        return true;
    }

    if (renderWithV2(element, expression, seq)) {
        return true;
    }

    return false;
};

const scheduleRetry = (element, expression, display, seq) => {
    const state = getElementState(element);
    state.attempts += 1;

    if (state.attempts > 120) {
        return;
    }

    state.timer = window.setTimeout(() => {
        const current = getElementState(element);

        if (current.seq !== seq) {
            return;
        }

        if (!tryRender(element, expression, display, seq)) {
            scheduleRetry(element, expression, display, seq);
        }
    }, 100);
};

const renderAscii = (element, expression, options) => {
    if (!element) {
        return;
    }

    void ensureMathJaxLoaded();

    const normalized = normalizeAscii(expression);
    const display = Boolean(options?.display);
    const state = getElementState(element);
    state.seq += 1;
    state.attempts = 0;
    const seq = state.seq;

    clearRetryTimer(element);

    if (normalized === '') {
        element.innerHTML = '';
        return;
    }

    renderFallback(element, normalized);

    if (!tryRender(element, normalized, display, seq)) {
        scheduleRetry(element, normalized, display, seq);
    }
};

// ── Mixed text + math ("rich text") rendering ───────────────────────────────
// Canonical renderer for a stored string that mixes plain text, newlines and
// backtick-delimited AsciiMath (e.g. "Solve `2x^2/3`\na) ...\nb) ..."). Every
// game play screen and builder preview should call renderRichText so behaviour
// (math segmentation + newline -> <br>) stays identical everywhere.

const normalizeDisplayText = (value) => String(value || '')
    .replace(/\r\n?/g, '\n')
    .replace(/\\r\\n/g, '\n')
    .replace(/\\n/g, '\n')
    .replace(/\\r/g, '\n');

const WORD_CHAR = /[\p{L}\p{M}]/u;

// letter`letter outside a span is the Uzbek apostrophe (qo`shimcha); inside an open
// span a backtick always closes it, so `x`ni still renders as math plus prose.
const isApostropheBacktick = (text, index) => index > 0
    && index + 1 < text.length
    && WORD_CHAR.test(text[index - 1])
    && WORD_CHAR.test(text[index + 1]);

const isEscapedBacktick = (text, index) => {
    let slashes = 0;

    for (let cursor = index - 1; cursor >= 0 && text[cursor] === '\\'; cursor -= 1) {
        slashes += 1;
    }

    return slashes % 2 === 1;
};

export const findMathSpans = (value) => {
    const text = String(value || '');
    const spans = [];
    let open = -1;
    let openLineEnd = -1;

    for (let index = text.indexOf('`'); index !== -1; index = text.indexOf('`', index + 1)) {
        if (isEscapedBacktick(text, index)) {
            continue;
        }

        if (open !== -1 && openLineEnd !== -1 && openLineEnd < index) {
            open = -1;
        }

        if (open === -1 && isApostropheBacktick(text, index)) {
            continue;
        }

        if (open === -1 || index === open + 1) {
            open = index;
            openLineEnd = text.indexOf('\n', index);
        } else {
            spans.push({ start: open, end: index + 1, body: text.slice(open + 1, index) });
            open = -1;
        }
    }

    return spans;
};

const hasNonFormulaText = (value) => {
    const text = String(value || '');
    let cursor = 0;

    for (const span of findMathSpans(text)) {
        if (/\S/.test(text.slice(cursor, span.start))) {
            return true;
        }

        cursor = span.end;
    }

    return /\S/.test(text.slice(cursor));
};

const hasRenderableText = (node) => Boolean(node) && String(node.textContent || '').trim() !== '';

const appendLineBreakIfNeeded = (container) => {
    if (!container || !container.lastChild) {
        return;
    }

    const last = container.lastChild;

    if (last.nodeType === 1 && last.tagName === 'BR') {
        return;
    }

    container.appendChild(document.createElement('br'));
};

// Only these scripts write an apostrophe as a backtick. A CJK neighbour makes
// isApostropheBacktick a false positive, so those delimiters stay raw rather than
// being folded into prose that hides the formula they were meant to open.
const APOSTROPHE_SCRIPT = /[\p{Script=Latin}\p{Script=Cyrillic}]/u;

// A backtick the scanner classified as the Uzbek apostrophe is prose, never a
// delimiter, so it renders as the apostrophe the author meant instead of leaking
// the raw character. Only ever called on regions findMathSpans left outside a span.
export const renderApostropheBackticks = (value) => {
    const text = String(value || '');

    if (!text.includes('`')) {
        return text;
    }

    let out = '';

    for (let index = 0; index < text.length; index += 1) {
        const prose = text[index] === '`'
            && !isEscapedBacktick(text, index)
            && isApostropheBacktick(text, index)
            && APOSTROPHE_SCRIPT.test(text[index - 1])
            && APOSTROPHE_SCRIPT.test(text[index + 1]);

        out += prose ? "'" : text[index];
    }

    return out;
};

const appendPlainText = (container, text) => {
    const raw = renderApostropheBackticks(text);

    if (!raw) {
        return;
    }

    const chunks = raw.split(/\r?\n/);

    chunks.forEach((chunk, index) => {
        if (index > 0) {
            container.appendChild(document.createElement('br'));
        }

        if (chunk !== '') {
            container.appendChild(document.createTextNode(chunk));
        }
    });
};

const renderRichText = (container, value, options = {}) => {
    if (!container) {
        return;
    }

    const text = normalizeDisplayText(value);
    const inlineClass = options.inlineClass || 'qmj-formula-inline';
    const blockClass = options.blockClass || 'qmj-formula-block';
    const flowClass = options.flowClass || 'qmj-rich-text';

    const buildFlow = () => {
        container.innerHTML = '';
        const flow = document.createElement('span');
        // asciimath2jax_ignore keeps the v2 startup DOM scan off text this renderer already segmented.
        flow.className = `${flowClass} asciimath2jax_ignore`;
        container.appendChild(flow);

        return flow;
    };

    const spans = findMathSpans(text);

    if (spans.length === 0) {
        const flow = buildFlow();
        appendPlainText(flow, text);

        return;
    }

    void ensureMathJaxLoaded();

    const displayByOption = Boolean(options.display);
    const displayAuto = Boolean(options.displayAuto);
    const hasMixedText = hasNonFormulaText(text);
    const formulaOnly = spans.length === 1 && !hasMixedText;
    const useDisplay = displayByOption || (displayAuto && (formulaOnly || hasMixedText));

    const flow = buildFlow();
    let lastIndex = 0;

    spans.forEach((span) => {
        appendPlainText(flow, text.slice(lastIndex, span.start));

        const expression = normalizeAscii(span.body);

        if (expression) {
            const trailingText = text.slice(span.end);

            if (useDisplay && hasMixedText && hasRenderableText(flow)) {
                appendLineBreakIfNeeded(flow);
            }

            const formulaNode = document.createElement('span');
            formulaNode.className = useDisplay ? blockClass : inlineClass;
            flow.appendChild(formulaNode);
            renderAscii(formulaNode, expression, { display: useDisplay });

            if (useDisplay && hasMixedText && /\S/.test(trailingText)) {
                appendLineBreakIfNeeded(flow);
            }
        }

        lastIndex = span.end;
    });

    appendPlainText(flow, text.slice(lastIndex));
};

// The v2 config auto-typesets backtick math already present in the served HTML,
// so a page carrying server-rendered math still needs the library at boot. A
// page whose text has no backticks does not, and that is most of them: the
// bundle is 343 KB across four requests.
const documentHasAsciiMath = () => {
    const body = document.body;

    if (!body) {
        return false;
    }

    // Text nodes only. `body.textContent` also returns the source of inline
    // <script> elements, where a JS template literal reads as a math delimiter.
    const walker = document.createTreeWalker(body, NodeFilter.SHOW_TEXT, {
        acceptNode(node) {
            const tag = node.parentElement?.tagName;

            return tag === 'SCRIPT' || tag === 'STYLE' || node.parentElement?.closest('.asciimath2jax_ignore')
                ? NodeFilter.FILTER_REJECT
                : NodeFilter.FILTER_ACCEPT;
        },
    });

    while (walker.nextNode()) {
        if (findMathSpans(walker.currentNode.nodeValue || '').length > 0) {
            return true;
        }
    }

    return false;
};

export const bootQuizMathJax = () => {
    if (window.QuizMathJax?.renderRichText) {
        if (documentHasAsciiMath()) {
            void ensureMathJaxLoaded();
        }

        return window.QuizMathJax;
    }

    window.QuizMathJax = {
        ensureLoaded: ensureMathJaxLoaded,
        isReady,
        normalizeAscii,
        renderAscii,
        renderRichText,
    };

    if (documentHasAsciiMath()) {
        void ensureMathJaxLoaded();
    }

    return window.QuizMathJax;
};

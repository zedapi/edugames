import { bootQuizMathJax } from './quiz-mathjax.js';

// Self-contained AsciiMath formula editor. Drop an `fx` button carrying
// `data-fx-open` next to any <input>/<textarea>; this module opens a modal,
// lets the teacher type/adjust an AsciiMath expression (with quick-insert
// buttons + live preview), and splices the backtick-wrapped result into the
// target field at the caret. Works with vanilla and Alpine builders alike via
// event delegation — no per-builder markup beyond the trigger button.
//
// Target resolution for a trigger button, in order:
//   1. data-fx-target="#cssSelector"  → that element
//   2. nearest ancestor [data-fx-field] → its first input/textarea
//   3. previous element sibling that is an input/textarea

const STYLE_ID = 'fx-editor-styles';
const MODAL_ID = 'fx-editor-modal';

const DEFAULT_I18N = {
    title: 'Formula kiritish',
    field: 'Maydon',
    label: 'AsciiMath formula',
    help: 'ASCII Math Help',
    preview: "Ko'rinish:",
    insert: "Qo'shish",
    cancel: 'Bekor qilish',
    inline: 'Matn ichida (inline)',
    placeholder: '2 xx 2/(3*x^2)',
};

const QUICK_INSERTS = [
    { label: 'x²', template: 'x^2' },
    { label: 'x₂', template: 'x_2' },
    { label: '√', template: 'sqrt(x)' },
    { label: 'a/b', template: '(a)/(b)' },
    { label: '(a+b)²', template: '(a+b)^2' },
    { label: 'π', template: 'pi' },
    { label: '∑', template: 'sum_(i=1)^n' },
    { label: '∫', template: 'int_a^b' },
    { label: 'lim', template: 'lim_(x->0)' },
    { label: '≤', template: ' <= ' },
    { label: '≥', template: ' >= ' },
    { label: '≠', template: ' != ' },
    { label: 'ubrace', template: 'ubrace(1+2+3)_("3 ta")' },
    { label: 'obrace', template: 'obrace(1+2+3)^("3 ta")' },
];

const STYLES = `
.fx-open{display:inline-flex;align-items:center;justify-content:center;cursor:pointer;border:1px solid transparent;background:transparent;color:#465fff;border-radius:10px;padding:0 .5rem;font-size:.85rem;font-weight:700;line-height:1;font-family:inherit;transition:background .15s,color .15s}
.fx-open:hover,.fx-open:focus-visible{background:#eef1ff}
html.dark .fx-open{color:#a5b4fc}
html.dark .fx-open:hover,html.dark .fx-open:focus-visible{background:rgba(70,95,255,.14)}
.fx-open i{font-style:italic}
.fx-backdrop{position:fixed;inset:0;z-index:2147483000;display:none;align-items:center;justify-content:center;background:rgba(15,23,42,.55);backdrop-filter:blur(2px);padding:16px}
.fx-backdrop.is-open{display:flex}
.fx-card{width:min(560px,96vw);max-height:92vh;overflow:auto;background:#fff;border-radius:16px;box-shadow:0 24px 60px rgba(15,23,42,.28);padding:20px 22px;font-family:'Segoe UI',system-ui,sans-serif;color:#1f2937}
.fx-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:4px}
.fx-title{font-size:1.15rem;font-weight:800;color:#0f172a}
.fx-x{border:none;background:#f1f5f9;color:#475569;width:34px;height:34px;border-radius:10px;cursor:pointer;font-size:1rem;line-height:1;display:inline-flex;align-items:center;justify-content:center}
.fx-x:hover{background:#e2e8f0}
.fx-field{font-size:.8rem;color:#64748b;margin-bottom:12px}
.fx-field b{color:#0f172a}
.fx-lbl{font-size:.8rem;font-weight:700;color:#334155;margin-bottom:6px}
.fx-input{width:100%;box-sizing:border-box;border:1px solid #cbd5e1;border-radius:12px;padding:12px 14px;font-size:1rem;font-family:'JetBrains Mono',ui-monospace,'Courier New',monospace;color:#0f172a;outline:none}
.fx-input:focus{border-color:#3b82f6;box-shadow:0 0 0 3px rgba(59,130,246,.18)}
.fx-quick{display:flex;flex-wrap:wrap;gap:7px;margin:12px 0 6px}
.fx-quick button{border:1px solid #dbe2ea;background:#f8fafc;color:#1e293b;border-radius:9px;padding:.34rem .6rem;font-size:.82rem;font-weight:600;cursor:pointer;line-height:1;font-family:inherit}
.fx-quick button:hover{background:#eef4ff;border-color:#9db8e6;color:#1f5fbf}
.fx-row{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-top:8px}
.fx-inline-lbl{display:inline-flex;align-items:center;gap:6px;font-size:.82rem;color:#475569;cursor:pointer}
.fx-help{font-size:.82rem;color:#2563eb;text-decoration:none}
.fx-help:hover{text-decoration:underline}
.fx-preview-lbl{font-size:.78rem;color:#64748b;margin:16px 0 6px}
.fx-preview{min-height:56px;border-radius:12px;background:#f1f5f9;padding:14px 16px;font-size:1.15rem;color:#0f172a;overflow-x:auto}
.fx-actions{display:flex;justify-content:flex-end;gap:10px;margin-top:18px}
.fx-btn{border-radius:11px;padding:.6rem 1.1rem;font-size:.9rem;font-weight:700;cursor:pointer;border:1px solid transparent;font-family:inherit}
.fx-btn-ghost{background:#fff;border-color:#cbd5e1;color:#334155}
.fx-btn-ghost:hover{background:#f8fafc}
.fx-btn-primary{background:#465fff;color:#fff}
.fx-btn-primary:hover{background:#3641f5}
.qmj-formula-block{display:block;margin:.25em 0}
.qmj-formula-inline{display:inline-block}
.fx-input:focus{border-color:#465fff;box-shadow:0 0 0 3px rgba(70,95,255,.18)}
.fx-quick button:hover{background:#eef1ff;border-color:#a9b6ff;color:#3641f5}
.fx-help{color:#465fff}
html.dark .fx-card{background:#111827;color:#e5e7eb;box-shadow:0 24px 60px rgba(0,0,0,.5)}
html.dark .fx-title{color:#f9fafb}
html.dark .fx-x{background:#1f2937;color:#9ca3af}
html.dark .fx-x:hover{background:#374151}
html.dark .fx-lbl{color:#d1d5db}
html.dark .fx-field{color:#9ca3af}
html.dark .fx-field b{color:#f9fafb}
html.dark .fx-input{background:#0b1220;border-color:#374151;color:#f3f4f6}
html.dark .fx-quick button{background:#1f2937;border-color:#374151;color:#d1d5db}
html.dark .fx-quick button:hover{background:#26324a;border-color:#465fff;color:#c7d2fe}
html.dark .fx-preview{background:#1f2937;color:#f3f4f6}
html.dark .fx-preview-lbl{color:#9ca3af}
html.dark .fx-btn-ghost{background:#111827;border-color:#374151;color:#d1d5db}
html.dark .fx-btn-ghost:hover{background:#1f2937}
`;

const state = {
    booted: false,
    i18n: { ...DEFAULT_I18N },
    target: null,
    selStart: 0,
    selEnd: 0,
    previewTimer: 0,
    els: {},
};

const injectStyles = () => {
    if (document.getElementById(STYLE_ID)) {
        return;
    }

    const style = document.createElement('style');
    style.id = STYLE_ID;
    style.textContent = STYLES;
    document.head.appendChild(style);
};

const buildModal = () => {
    if (document.getElementById(MODAL_ID)) {
        return document.getElementById(MODAL_ID);
    }

    const i18n = state.i18n;
    const backdrop = document.createElement('div');
    backdrop.id = MODAL_ID;
    backdrop.className = 'fx-backdrop';
    backdrop.innerHTML = `
        <div class="fx-card" role="dialog" aria-modal="true" aria-labelledby="fxTitle" tabindex="-1">
            <div class="fx-head">
                <div class="fx-title" id="fxTitle"></div>
                <button type="button" class="fx-x" data-fx-cancel aria-label="close">&times;</button>
            </div>
            <div class="fx-field" data-fx-fieldlabel hidden></div>
            <div class="fx-lbl" data-fx-inputlabel></div>
            <input type="text" class="fx-input" data-fx-input spellcheck="false" autocomplete="off">
            <div class="fx-quick" data-fx-quick></div>
            <div class="fx-row" style="justify-content:flex-end">
                <a class="fx-help" data-fx-help href="https://asciimath.org/#syntax" target="_blank" rel="noopener"></a>
            </div>
            <div class="fx-preview-lbl" data-fx-previewlabel></div>
            <div class="fx-preview" data-fx-preview></div>
            <div class="fx-actions">
                <button type="button" class="fx-btn fx-btn-ghost" data-fx-cancel></button>
                <button type="button" class="fx-btn fx-btn-primary" data-fx-ok></button>
            </div>
        </div>`;
    document.body.appendChild(backdrop);

    const q = (sel) => backdrop.querySelector(sel);
    const els = {
        backdrop,
        card: q('.fx-card'),
        title: q('#fxTitle'),
        fieldLabel: q('[data-fx-fieldlabel]'),
        inputLabel: q('[data-fx-inputlabel]'),
        input: q('[data-fx-input]'),
        quick: q('[data-fx-quick]'),
        help: q('[data-fx-help]'),
        previewLabel: q('[data-fx-previewlabel]'),
        preview: q('[data-fx-preview]'),
        ok: q('[data-fx-ok]'),
    };

    els.title.textContent = i18n.title;
    els.inputLabel.textContent = i18n.label;
    els.input.placeholder = i18n.placeholder;
    els.help.textContent = i18n.help;
    els.previewLabel.textContent = i18n.preview;
    els.ok.textContent = i18n.insert;
    backdrop.querySelectorAll('[data-fx-cancel]').forEach((btn) => {
        if (!btn.classList.contains('fx-x')) {
            btn.textContent = i18n.cancel;
        }
    });

    QUICK_INSERTS.forEach((item) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = item.label;
        btn.addEventListener('click', () => insertTemplate(item.template));
        els.quick.appendChild(btn);
    });

    els.input.addEventListener('input', schedulePreview);
    els.ok.addEventListener('click', applyFormula);
    backdrop.querySelectorAll('[data-fx-cancel]').forEach((btn) => {
        btn.addEventListener('click', closeModal);
    });

    state.els = els;

    return backdrop;
};

const insertTemplate = (template) => {
    const input = state.els.input;
    const start = input.selectionStart ?? input.value.length;
    const end = input.selectionEnd ?? start;
    input.value = input.value.slice(0, start) + template + input.value.slice(end);
    const caret = start + template.length;
    input.focus();
    input.setSelectionRange(caret, caret);
    renderPreview();
};

const schedulePreview = () => {
    window.clearTimeout(state.previewTimer);
    state.previewTimer = window.setTimeout(renderPreview, 140);
};

const renderPreview = () => {
    const expr = String(state.els.input.value || '').trim();
    const display = false;

    if (expr === '') {
        state.els.preview.innerHTML = '';

        return;
    }

    if (window.QuizMathJax?.renderAscii) {
        window.QuizMathJax.renderAscii(state.els.preview, expr, { display });
    } else {
        state.els.preview.textContent = '`' + expr + '`';
    }
};

const FIELD_SELECTOR = 'textarea, input[type="text"], input:not([type])';

const resolveTarget = (button) => {
    const selector = button.getAttribute('data-fx-target');

    if (selector) {
        const byId = document.querySelector(selector);
        if (byId) {
            return byId;
        }
    }

    const field = button.closest('[data-fx-field]');
    if (field) {
        const input = field.querySelector(FIELD_SELECTOR);
        if (input) {
            return input;
        }
    }

    let sibling = button.previousElementSibling;
    while (sibling) {
        if (sibling.matches?.(FIELD_SELECTOR)) {
            return sibling;
        }
        const nested = sibling.querySelector?.(FIELD_SELECTOR);
        if (nested) {
            return nested;
        }
        sibling = sibling.previousElementSibling;
    }

    return null;
};

const openModal = (target, fieldLabel) => {
    if (!target) {
        return;
    }

    buildModal();
    const els = state.els;
    state.target = target;
    state.selStart = Number.isFinite(target.selectionStart) ? target.selectionStart : target.value.length;
    state.selEnd = Number.isFinite(target.selectionEnd) ? target.selectionEnd : state.selStart;

    const selected = String(target.value || '').slice(state.selStart, state.selEnd).trim();
    const seed = selected.replace(/^`+/, '').replace(/`+$/, '').trim();
    els.input.value = seed;

    if (fieldLabel) {
        els.fieldLabel.innerHTML = `${state.i18n.field}: <b></b>`;
        els.fieldLabel.querySelector('b').textContent = fieldLabel;
        els.fieldLabel.hidden = false;
    } else {
        els.fieldLabel.hidden = true;
    }

    els.backdrop.classList.add('is-open');
    renderPreview();
    window.setTimeout(() => {
        els.input.focus();
        els.input.setSelectionRange(els.input.value.length, els.input.value.length);
    }, 20);
};

const closeModal = () => {
    if (state.els.backdrop) {
        state.els.backdrop.classList.remove('is-open');
    }
    state.target = null;
};

const applyFormula = () => {
    const target = state.target;
    if (!target) {
        closeModal();

        return;
    }

    const expr = String(state.els.input.value || '').trim().replace(/^`+/, '').replace(/`+$/, '').trim();

    if (expr === '') {
        closeModal();

        return;
    }

    const inline = true;
    const wrapped = '`' + expr + '`';
    const value = inline ? wrapped : '\n' + wrapped + '\n';

    const before = target.value.slice(0, state.selStart);
    const after = target.value.slice(state.selEnd);
    target.value = before + value + after;

    const caret = before.length + value.length;
    target.focus();
    try {
        target.setSelectionRange(caret, caret);
    } catch (_) {
        // ignore inputs that don't support selection
    }
    target.dispatchEvent(new Event('input', { bubbles: true }));
    target.dispatchEvent(new Event('change', { bubbles: true }));

    closeModal();
};

export const bootFormulaEditor = (options = {}) => {
    bootQuizMathJax();

    if (options.i18n) {
        state.i18n = { ...DEFAULT_I18N, ...options.i18n };
    } else if (window.__FX_I18N__) {
        state.i18n = { ...DEFAULT_I18N, ...window.__FX_I18N__ };
    }

    if (state.booted) {
        return;
    }

    state.booted = true;
    injectStyles();

    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('[data-fx-open]');
        if (!button) {
            return;
        }
        event.preventDefault();
        const label = button.getAttribute('data-fx-label') || '';
        openModal(resolveTarget(button), label);
    });

    document.addEventListener('keydown', (event) => {
        if (state.els.backdrop?.classList.contains('is-open') && event.key === 'Escape') {
            closeModal();

            return;
        }

        if ((event.ctrlKey || event.metaKey) && (event.key === 'm' || event.key === 'M')) {
            const active = document.activeElement;
            if (active && active.matches?.('input[data-fx-field-input], textarea[data-fx-field-input]')) {
                event.preventDefault();
                openModal(active, active.getAttribute('data-fx-label') || '');
            }
        }
    });
};

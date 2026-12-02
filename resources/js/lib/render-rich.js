import { bootQuizMathJax } from './quiz-mathjax.js';

// Importing this module boots the shared AsciiMath runtime and exposes a
// safe rich-text renderer (math + newlines) with a plain-text fallback.
bootQuizMathJax();

export const renderRich = (element, value, options = {}) => {
    if (!element) {
        return;
    }

    if (window.QuizMathJax && typeof window.QuizMathJax.renderRichText === 'function') {
        window.QuizMathJax.renderRichText(element, value, options);
    } else {
        element.textContent = String(value ?? '');
    }
};

// Exposed globally so blade Alpine directives (x-effect) can render math
// without importing anything, e.g. x-effect="window.renderRich($el, value)".
if (typeof window !== 'undefined') {
    window.renderRich = renderRich;
}

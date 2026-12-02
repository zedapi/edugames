import { bootQuizMathJax } from './lib/quiz-mathjax.js';

// Preview pages typeset through renderRichText only; the v2 startup scan would pair backtick apostrophes in titles.
window.MathJax = window.MathJax || {};
window.MathJax.skipStartupTypeset = true;
bootQuizMathJax();

// Preview surfaces reuse the shared renderer so a question set is segmented and
// typeset exactly the way the play screen does it.
function renderTextWithMath(element) {
    const source = String(element.textContent || '').trim();
    element.replaceChildren();

    if (!source || !window.QuizMathJax?.renderRichText) {
        element.textContent = source;
        return;
    }

    window.QuizMathJax.renderRichText(element, source, {
        displayAuto: element.getAttribute('data-display-auto') === 'true',
        display: element.getAttribute('data-display') === 'block',
        flowClass: 'inline-block w-full',
        blockClass: 'block w-full overflow-x-auto',
        inlineClass: 'inline-flex min-w-0 max-w-full items-center',
    });
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-quiz-rich-text]').forEach(renderTextWithMath);
});

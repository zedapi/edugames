import { expect, test } from '@playwright/test';

const DEMO_URL = '/uz/games/tug-of-war/chemistry';

function trackRequests(page) {
    const seen = [];
    page.on('request', (request) => seen.push(request.url()));

    return seen;
}

test('does not download MathJax on a demo page whose questions are plain text', async ({ page }) => {
    const requested = trackRequests(page);

    await page.goto(DEMO_URL, { waitUntil: 'networkidle' });
    await page.waitForTimeout(2500);

    // 343 KB across four requests, on a page with no backtick-delimited math.
    const mathjax = requested.filter((url) => /\/mathjax\//i.test(url));
    expect(mathjax, mathjax.join('\n')).toEqual([]);

    // The library still has to arrive for a question that does carry math.
    const loadsOnDemand = await page.evaluate(async () => {
        const host = document.createElement('div');
        document.body.appendChild(host);
        window.QuizMathJax.renderRichText(host, 'Yeching `2x^2/3`');

        for (let i = 0; i < 60 && !document.querySelector('script[data-quiz-mathjax-loader="1"]'); i++) {
            await new Promise((resolve) => setTimeout(resolve, 100));
        }

        return Boolean(document.querySelector('script[data-quiz-mathjax-loader="1"]'));
    });

    expect(loadsOnDemand).toBe(true);
});

// renderApostropheBackticks is only safe because it runs on the regions
// findMathSpans left outside a span. The unit tests call it directly, so this is
// the case that exercises the confinement through renderRichText itself.
test('rewrites apostrophes around a formula without touching the formula', async ({ page }) => {
    await page.goto(DEMO_URL, { waitUntil: 'networkidle' });

    const result = await page.evaluate(async () => {
        const host = document.createElement('div');
        document.body.appendChild(host);
        window.QuizMathJax.renderRichText(host, 'qo`shimcha `2x^2/3` bo`lim');

        for (let i = 0; i < 80 && !host.querySelector('.MathJax, .MathJax_CHTML, .mjx-chtml'); i++) {
            await new Promise((resolve) => setTimeout(resolve, 100));
        }

        const formula = host.querySelector('.MathJax, .MathJax_CHTML, .mjx-chtml');
        const prose = [...host.querySelectorAll('*')]
            .filter((node) => !node.closest('.MathJax, .MathJax_CHTML, .mjx-chtml'))
            .map((node) => [...node.childNodes].filter((n) => n.nodeType === 3).map((n) => n.nodeValue).join(''))
            .join('');

        return { typeset: Boolean(formula), prose };
    });

    expect(result.typeset).toBe(true);
    expect(result.prose).toContain("qo'shimcha");
    expect(result.prose).toContain("bo'lim");
    expect(result.prose).not.toContain('`');
});

test('does not download the background music before the round starts', async ({ page }) => {
    const requested = trackRequests(page);

    await page.goto(DEMO_URL, { waitUntil: 'networkidle' });
    await page.waitForTimeout(2500);

    expect(requested.filter((url) => /audio(-1)?\.mp3/.test(url))).toEqual([]);

    const music = await page.evaluate(() => {
        const el = document.getElementById('backgroundMusic');

        return el ? { preload: el.preload, readyState: el.readyState } : null;
    });

    expect(music).not.toBeNull();
    expect(music.preload).toBe('none');
    expect(music.readyState).toBe(0);
});

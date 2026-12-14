import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const CSS = readFileSync(path.resolve(HERE, '../../resources/css/app.css'), 'utf8');

// The header row is `.dashboard-header-bar`: title, the page's rail and the page's
// primary action (O-393). This spec drives the layout directly, because the defect it
// guards was a grid-sizing one: an open-ended rail inside the row sized the columns by
// its own content, which starved the title to one word per line and pushed the action
// off the card (production, 2026-12-14).
const page = (bar) => `<!doctype html><html lang="uz"><head><meta charset="utf-8">
<style>
  :root { --radius-lg: 12px; --radius-md: 8px; --surface-bg: #fff; --surface-border: #eee;
          --color-gray-100: #f2f4f7; --color-gray-400: #98a2b3; --color-gray-500: #667085;
          --color-gray-700: #344054; --color-gray-800: #1d2939; --color-gray-900: #101828;
          --color-gray-200: #e4e7ec; --color-brand-500: #465fff; --shadow-theme-xs: 0 1px 2px rgba(16,24,40,.05);
          --text-strong: #101828; --text-muted: #667085; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 16px/1.5 system-ui, sans-serif; }
  .shell { padding: 0 24px; }
  .card { border: 1px solid #eee; border-radius: 12px; background: #fff; }
  .dashboard-surface-header { padding: 20px; }
  .block { display: block; }
  .dashboard-page-header { display: flex; flex-direction: column; flex: 1 1 0%; min-width: 0; align-items: flex-start; }
  .dashboard-page-heading { display: flex; width: 100%; min-width: 0; align-items: center; gap: 1rem; }
  .dashboard-page-copy { flex: 1 1 auto; min-width: 0; }
  .dashboard-page-title { font-size: 1.5rem; font-weight: 600; margin: 0; }
  .dashboard-page-subtitle { margin: .5rem 0 0; color: #667085; }
  .dashboard-page-actions { display: flex; flex: 0 0 auto; align-items: center; gap: .75rem; }
${CSS.slice(CSS.indexOf('  .ui-tabs {'), CSS.indexOf('  .dashboard-meta-pill {'))}
${CSS.slice(CSS.indexOf('  .dashboard-header-bar {'), CSS.indexOf('  .dashboard-page-title {'))}
</style></head>
<body><div class="shell"><section class="card"><div class="dashboard-surface-header block">${bar}</div></section></div></body></html>`;

const header = `
  <div class="dashboard-page-header">
    <div class="dashboard-page-heading">
      <div class="dashboard-page-copy">
        <h1 class="dashboard-page-title">Yangiliklar va qo'llanmalar</h1>
        <p class="dashboard-page-subtitle">EduGames.uz yangiliklari, qo'llanmalari va platforma bo'yicha foydali maqolalar.</p>
      </div>
    </div>
  </div>`;

const rail = (count, extra = '') => `
  <div class="ui-tabs no-scrollbar${extra}" role="group">
    ${Array.from({ length: count }, (_, i) => `<a class="ui-tab" href="#"><span class="ui-tab__label">Kategoriya nomi ${i + 1}</span><span class="ui-tab__count">9</span></a>`).join('')}
  </div>`;

const actions = `<div class="dashboard-page-actions">${rail(2)}</div>`;

const geometry = () => {
    const doc = document.documentElement;
    const card = document.querySelector('.card');
    const act = document.querySelector('.dashboard-header-bar > .dashboard-page-actions');
    const title = document.querySelector('.dashboard-page-title');
    const wide = document.querySelector('.ui-tabs--wide');

    return {
        pageOverflow: doc.scrollWidth - doc.clientWidth,
        titleWidth: Math.round(title.getBoundingClientRect().width),
        titleLines: Math.round(title.getBoundingClientRect().height / parseFloat(getComputedStyle(title).lineHeight || '24')),
        actionInside: act ? act.getBoundingClientRect().right <= card.getBoundingClientRect().right + 1 : null,
        wideScrolls: wide ? wide.scrollWidth > wide.clientWidth : null,
        wideInside: wide ? wide.getBoundingClientRect().right <= card.getBoundingClientRect().right + 1 : null,
    };
};

for (const width of [1280, 1920]) {
    test(`an open-ended rail under the header row keeps the title and the action at ${width}`, async ({ page: tab }) => {
        await tab.setViewportSize({ width, height: 900 });
        await tab.setContent(
            page(`<div class="dashboard-header-bar">${header}${actions}</div>${rail(14, ' ui-tabs--wide')}`),
            { waitUntil: 'domcontentloaded' },
        );

        const m = await tab.evaluate(geometry);

        expect(m.pageOverflow, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(m.titleLines, 'the title is one line, not one word per line').toBeLessThanOrEqual(1);
        expect(m.titleWidth, 'the title column is not starved').toBeGreaterThanOrEqual(240);
        expect(m.actionInside, 'the page action stays inside the card').toBe(true);
        expect(m.wideInside, 'the rail stays inside the card').toBe(true);
        expect(m.wideScrolls, 'the rail scrolls its own overflow instead of widening the row').toBe(true);
    });

    test(`a rail inside the header row never starves the title at ${width}`, async ({ page: tab }) => {
        await tab.setViewportSize({ width, height: 900 });
        await tab.setContent(
            page(`<div class="dashboard-header-bar">${header}${rail(4, ' ui-tabs--scroll')}${actions}</div>`),
            { waitUntil: 'domcontentloaded' },
        );

        const m = await tab.evaluate(geometry);

        expect(m.pageOverflow, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(m.titleWidth, 'the title column keeps at least its floor').toBeGreaterThanOrEqual(190);
        expect(m.actionInside, 'the page action stays inside the card').toBe(true);
    });
}

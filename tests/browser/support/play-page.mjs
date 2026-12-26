import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expandPlayTopbar } from './play-topbar.mjs';
import { expandResultWindow } from './result-window.mjs';
import { expandSettingsCard } from './settings-card.mjs';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
export const BUILD_DIR = path.join(ROOT, 'public/build');

export const read = (relative) => readFileSync(path.join(ROOT, relative), 'utf8');

export const viteTags = (entries, { scripts: withScripts = true } = {}) => {
    const manifest = JSON.parse(readFileSync(path.join(BUILD_DIR, 'manifest.json'), 'utf8'));
    const styles = new Set();
    const scripts = [];

    const collect = (key) => {
        const chunk = manifest[key];

        for (const css of chunk.css ?? []) {
            styles.add(css);
        }

        for (const imported of chunk.imports ?? []) {
            collect(imported);
        }
    };

    for (const entry of entries) {
        if (entry.endsWith('.css')) {
            styles.add(manifest[entry].file);
        } else {
            collect(entry);
            scripts.push(manifest[entry].file);
        }
    }

    return [
        ...[...styles].map((file) => `<link rel="stylesheet" href="/build/${file}">`),
        ...(withScripts ? scripts : []).map((file) => `<script type="module" src="/build/${file}"></script>`),
    ].join('\n');
};

export const translate = (key) => {
    const [group, ...segments] = key.split('.');
    const file = path.join(ROOT, `lang/en/${group}.php`);
    const leaf = segments.at(-1);
    const match = existsSync(file) && leaf
        ? readFileSync(file, 'utf8').match(new RegExp(`'${leaf}'\\s*=>\\s*(['"])((?:\\\\.|(?!\\1).)*)\\1`))
        : null;

    return match ? match[2].replace(/\\(['"])/g, '$1') : key;
};

const mediaUrl = (source) => `/assets/${JSON.parse(read('public/assets/media-manifest.json'))[source] ?? source}`;

const renderBlade = (source) => expandSettingsCard(expandResultWindow(expandPlayTopbar(source, translate), translate), translate)
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')
    .replace(/\{!![\s\S]*?!!\}/g, '')
    .replace(/@json\(\\App\\Support\\LegalDocuments[^;]*;/g, "'2026-01-01';")
    .replace(/@php[\s\S]*?@endphp/g, '')
    .replace(/\{\{\s*__\('([^']+)'[^}]*\}\}/g, (_, key) => translate(key))
    .replace(/\{\{\s*\\App\\Support\\MediaAsset::url\('([^']+)'\)\s*\}\}/g, (_, source) => mediaUrl(source))
    .replace(/\{\{[\s\S]*?\}\}/g, '')
    .replace(/^\s*@(if|elseif|else|endif|foreach|endforeach|include|auth|endauth)\b.*$/gm, '')
    .replace(/<x-menu\.icon\s+name="[^"]*"([^>]*?)\s*\/>/g, '<svg viewBox="0 0 24 24" width="24" height="24"$1></svg>');

export const playPage = (view, boot, { drop = null, notice = null, bodyTag = null } = {}) => {
    const source = read(`resources/views/pages/games/${view}.blade.php`);
    const blade = drop ? source.replace(drop, '') : source;
    const viewport = blade.match(/<meta name="viewport"[^>]*>/)[0];
    const vite = blade.match(/@vite\(([^)]*)\)/)[1].replace(/'/g, '"');
    const entries = vite.startsWith('[') ? JSON.parse(vite) : [JSON.parse(vite)];
    const opening = blade.match(/<body[^>]*>/)[0];
    const body = blade.slice(blade.indexOf(opening) + opening.length, blade.indexOf('</body>'))
        .replace("@include('partials.cookie-consent')", () => notice ?? read('resources/views/partials/cookie-consent.blade.php'));

    return `<!doctype html><html lang="en"><head><meta charset="utf-8">${viewport}<title>${view} harness</title>
<script>${boot}</script>
${viteTags(entries)}
</head>${bodyTag?.(opening) ?? '<body>'}${renderBlade(body)}</body></html>`;
};

const PAGE_FIXTURES = JSON.parse(readFileSync(new URL('./play-topbar-pages.fixture.json', import.meta.url), 'utf8'));

const attributeList = (attributes) => Object.entries(attributes).map(([name, value]) => ` ${name}="${value.replace(/"/g, '&quot;')}"`).join('');

export const fixturePageNames = Object.keys(PAGE_FIXTURES);

export const fixturePage = (name) => {
    const page = PAGE_FIXTURES[name];
    const open = page.ancestors.map(({ tag, attributes }) => `<${tag}${attributeList(attributes)}>`).join('');
    const close = [...page.ancestors].reverse().map(({ tag }) => `</${tag}>`).join('');

    return `<!doctype html><html${attributeList(page.html)}><head><meta charset="utf-8"><meta name="viewport" content="${page.viewport}"><title>${name} harness</title>
${viteTags(page.entries, { scripts: false })}
</head><body${attributeList(page.body)}>${open}${page.headings.join('')}${page.header}${close}</body></html>`;
};

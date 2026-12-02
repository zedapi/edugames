import { readFileSync } from 'node:fs';

const FIXTURE = JSON.parse(readFileSync(new URL('./play-topbar.fixture.json', import.meta.url), 'utf8'));

const PROPS = new Set(['class', 'tone', 'icon', 'label', 'brand-href', 'heading']);

const slot = (body, name) => body.match(new RegExp(`<x-slot:${name}>([\\s\\S]*?)</x-slot:${name}>`))?.[1] ?? '';

const fill = (template, values) => Object.entries(values).reduce((html, [key, value]) => html.replaceAll(`__${key}__`, () => value), template);

const attributesOf = (source) => [...source.matchAll(/([:\w-]+)="([^"]*)"/g)].map(([, name, value]) => ({ name, value }));

const toneClass = (attributes, base) => {
    const tone = attributes.find(({ name }) => name === 'tone')?.value;
    const extra = attributes.find(({ name }) => name === 'class')?.value;

    return [base, tone && `${base}--${tone}`, extra].filter(Boolean).join(' ');
};

const passThrough = (attributes) => attributes
    .filter(({ name }) => !name.startsWith(':') && !PROPS.has(name))
    .map(({ name, value }) => ` ${name}="${value}"`)
    .join('');

const TAG = (name) => new RegExp(`<x-games\\.${name}\\b((?:"[^"]*"|[^>"])*)>([\\s\\S]*?)<\\/x-games\\.${name}>`, 'g');

export const expandPlayTopbar = (source, translate = (key) => key, { heading = 'Harness set', href = '/' } = {}) => source
    .replace(TAG('play-topbar-pill'), (_, raw, body) => {
        const attributes = attributesOf(raw);

        return fill(FIXTURE.pill, {
            CLASS: toneClass(attributes, 'game-play-topbar__pill'),
            ATTRS: passThrough(attributes),
            LABEL: translate(raw.match(/:label="__\('([^']+)'\)"/)?.[1] ?? attributes.find(({ name }) => name === 'label')?.value ?? ''),
            ICON: `<x-menu.icon name="${attributes.find(({ name }) => name === 'icon')?.value ?? ''}" aria-hidden="true" />`,
            SLOT: body,
        });
    })
    .replace(TAG('play-topbar'), (_, raw, body) => {
        const attributes = attributesOf(raw);
        const linked = attributes.some(({ name }) => name === 'brand-href' || name === ':brand-href');
        const named = attributes.some(({ name }) => name === 'heading' || name === ':heading');
        const template = linked ? FIXTURE.bar : FIXTURE.barWithoutLink;

        return fill(named ? template : template.replace('<h1 class="sr-only">__HEADING__</h1>', ''), {
            CLASS: toneClass(attributes, 'game-play-topbar'),
            ATTRS: passThrough(attributes),
            HEADING: heading,
            HREF: href,
            START: slot(body, 'start'),
            END: slot(body, 'end'),
        });
    });

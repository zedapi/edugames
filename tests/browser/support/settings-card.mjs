import { readFileSync } from 'node:fs';

const source = (name) => readFileSync(new URL(`../../../resources/views/components/game/${name}.blade.php`, import.meta.url), 'utf8')
    .replace(/@props\([\s\S]*?\]\)\s*/, '');

const ATTRIBUTE = /([:@\w.-]+)(?:="([^"]*)")?/g;

const PROPS = {
    'settings-card': ['id', 'title', 'titleId', 'closeId', 'closeLabel'],
    'settings-stepper': ['label', 'tone', 'icon', 'value', 'valueId', 'labelId'],
    'settings-switch': ['label', 'tone', 'icon', 'iconOff', 'checked', 'labelId'],
    'settings-action': ['label', 'tone', 'icon', 'labelId'],
    'settings-ground': ['label', 'labelId'],
};

const camel = (name) => name.replace(/-(\w)/g, (_, letter) => letter.toUpperCase());

const parse = (raw) => Object.fromEntries([...raw.matchAll(ATTRIBUTE)].map(([, name, value]) => [name, value ?? true]));

const written = (attributes) => Object.entries(attributes)
    .map(([name, value]) => (value === true ? ` ${name}` : ` ${name}="${value}"`))
    .join('');

const bag = (classes, defaults, own) => written({ ...defaults, ...own, class: [...classes, own.class].filter(Boolean).join(' ') });

const evaluate = (expression, values, translate) => {
    const script = expression
        .replace(/__\('([^']+)'\)/g, (_, key) => JSON.stringify(translate(key)))
        .replace(/\$(\w+)\.('[^']*')/g, '$$$1 + $2')
        .replace(/\$(\w+)/g, 'values.$1');

    return new Function('values', `return (${script});`)(values) ?? '';
};

const fill = (name, attributes, values, body, translate) => source(name)
    .replace(/@include\([^\n]*\n/g, '')
    .replace(/@if \(\$(\w+)\)([\s\S]*?)@endif/g, (_, key, block) => {
        const [then, otherwise = ''] = block.split('@else');

        return values[key] ? then : otherwise;
    })
    .replace(/\{\{ \$(down|up)->attributes->[^}]*\}\}/g, (_, slot) => bag(['view-btn'], { type: 'button' }, values[slot]))
    .replace(/\{\{ \$attributes->class\(\['game-settings__row'\]\)[^}]*\}\}/g, () => bag(['game-settings__row'], { type: 'button' }, attributes))
    .replace(/\{\{ \$attributes->class\(\['view-controls-panel'\]\) \}\}/g, () => bag(['view-controls-panel'], {}, attributes))
    .replace(/\{\{ \$attributes->class\(\['view-group', 'view-group--background'\]\) \}\}/g, () => bag(['view-group', 'view-group--background'], {}, attributes))
    .replace(/\{\{ \$attributes->class\(\['view-group', 'view-group--zoom'[^}]*\}\}/g, () => bag(
        ['view-group', values.tone === 'size' ? 'view-group--zoom' : 'view-group--audio'],
        { 'aria-label': values.label },
        attributes,
    ))
    .replace(/:name="\$(\w+)"/g, (_, key) => `name="${values[key]}"`)
    .replace(/\{\{ \$lead \}\}/g, () => values.lead)
    .replace(/\{\{ \$slot \}\}/g, () => body)
    .replace(/\{\{ ((?:[^}]|\}(?!\}))+?) \}\}/g, (_, expression) => evaluate(expression, values, translate));

export const expandSettingsCard = (markup, translate = (key) => key) => {
    const expand = (input) => input.replace(
        /<x-game\.(settings-(?:card|stepper|switch|action|ground))\b((?:"[^"]*"|[^>"])*?)(?:\/>|>([\s\S]*?)<\/x-game\.\1>)/g,
        (_, name, raw, body = '') => {
            const values = Object.fromEntries(PROPS[name].map((prop) => [prop, null]));
            const attributes = {};

            for (const [key, given] of Object.entries(parse(raw))) {
                const bound = key.startsWith(':');
                const prop = camel(bound ? key.slice(1) : key);
                const resolved = bound ? evaluate(given, {}, translate) : given;

                if (PROPS[name].includes(prop)) {
                    values[prop] = resolved;
                } else {
                    attributes[key] = resolved;
                }
            }

            const inner = expand(body).replace(/<x-slot:(\w+)((?:"[^"]*"|[^>"])*)>([\s\S]*?)<\/x-slot:\1>/g, (slot, key, slotRaw, content) => {
                values[key] = key === 'lead' ? content : parse(slotRaw);

                return '';
            });

            return fill(name, attributes, values, inner, translate);
        },
    );

    return expand(markup);
};

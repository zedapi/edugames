import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');

export const onlineQuizSource = () => readFileSync(resolve(ROOT, 'resources/online-quiz/script.js'), 'utf8');

export function functionSource(source, name) {
    let start = source.indexOf(`function ${name}(`);

    if (start === -1) {
        throw new Error(`resources/online-quiz/script.js defines no ${name}`);
    }

    if (source.slice(start - 6, start) === 'async ') {
        start -= 6;
    }

    let depth = 0;
    let index = source.indexOf('{', start);

    for (; index < source.length; index++) {
        if (source[index] === '{') depth++;
        if (source[index] === '}') {
            depth--;
            if (depth === 0) break;
        }
    }

    return source.slice(start, index + 1);
}

export function loadOnlineQuizFunctions(names, scope) {
    const source = onlineQuizSource();
    const body = names.map((name) => functionSource(source, name)).join('\n')
        + `\nreturn { ${names.join(', ')} };`;
    const keys = Object.keys(scope);

    // eslint-disable-next-line no-new-func
    return new Function(...keys, body)(...keys.map((key) => scope[key]));
}

export function fakeAlertTarget() {
    const classes = new Set(['hidden']);

    return {
        innerHTML: '',
        classList: {
            add: (...names) => names.forEach((name) => classes.add(name)),
            remove: (...names) => names.forEach((name) => classes.delete(name)),
            contains: (name) => classes.has(name),
        },
        querySelectorAll: () => [],
    };
}

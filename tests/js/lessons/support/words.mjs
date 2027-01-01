import { readFileSync } from 'node:fs';

export function readWords(locale) {
    const source = readFileSync(new URL(`../../../../lang/${locale}/lessons.php`, import.meta.url), 'utf8');
    const body = source.slice(source.indexOf('return [') + 'return '.length, source.lastIndexOf(';'));
    const code = body.replace(/'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|=>|\[|\]/g, (piece) => ({ '=>': ':', '[': '{', ']': '}' })[piece] ?? piece);

    return Function(`return (${code});`)();
}

export const sceneWords = (locale) => readWords(locale).present.scene;

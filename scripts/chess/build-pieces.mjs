import {readFileSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';

const [sourceDir, outFile] = process.argv.slice(2);

if (!sourceDir || !outFile) {
    process.stderr.write('usage: node scripts/chess/build-pieces.mjs <source-dir> <out-file>\n');
    process.exit(2);
}

const types = ['K', 'Q', 'R', 'B', 'N', 'P'];
const scale = (40 / 45).toFixed(6);
const groups = [];

for (const color of ['w', 'b']) {
    for (const type of types) {
        const source = readFileSync(join(sourceDir, `${color}${type}.svg`), 'utf8');
        const inner = source
            .replace(/^[\s\S]*?<svg[^>]*>/, '')
            .replace(/<\/svg>\s*$/, '')
            .replace(/\s+id="[^"]*"/g, '')
            .trim();
        groups.push(`<g id="${color}${type.toLowerCase()}" transform="scale(${scale})">\n${inner}\n</g>`);
    }
}

const sprite = `<?xml version="1.0" encoding="UTF-8"?>
<svg width="40px" height="40px" viewBox="0 0 40 40" version="1.1" xmlns="http://www.w3.org/2000/svg">
<title>Standard chess pieces</title>
${groups.join('\n')}
</svg>
`;

writeFileSync(outFile, sprite);

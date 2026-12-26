import { readFileSync } from 'node:fs';

const COMPONENT = readFileSync(new URL('../../../resources/views/components/game/result-window.blade.php', import.meta.url), 'utf8')
    .replace(/@props\([\s\S]*?\]\)\s*/, '');

const slot = (body, name) => body.match(new RegExp(`<x-slot:${name}>([\\s\\S]*?)</x-slot:${name}>`))?.[1] ?? '';

/** Fills the shipped component the way Blade does, for the pages the harness builds from their source. */
export const expandResultWindow = (source, translate = (key) => key) => source
    .replace(/<x-game\.result-window\b((?:"[^"]*"|[^>"])*)>([\s\S]*?)<\/x-game\.result-window>/g, (_, raw, body) => {
        const id = raw.match(/(?:^|\s)id="([^"]+)"/)[1];
        const eyebrow = raw.match(/:eyebrow="__\('([^']+)'\)"/)?.[1] ?? '';
        const links = slot(body, 'links');

        const film = /\sfilm(\s|$)/.test(raw);

        return COMPONENT
            .replace(/@if \(\$art\)[\s\S]*?@else([\s\S]*?)@endif/, (block, content) => content)
            .replace(/@if \(\$(closeLabel|score|facts|detail|copy)\)[\s\S]*?@endif/g, '')
            .replace(/@if \(\$teams\)([\s\S]*?)@endif/, (block, content) => (/\steams(\s|$)/.test(raw) ? content : ''))
            .replace(/@foreach \(\[1, 2\] as \$team\)([\s\S]*?)@endforeach/, (block, content) => [1, 2]
                .map((team) => content.replace(/\{\{ \$team \}\}/g, String(team))).join(''))
            .replace(/@if \(\$links[^\n]*\n([\s\S]*?)@endif/, (block, content) => (links.trim() ? content : ''))
            .replace(/\{\{ \$attributes[^}]*\}\}/, `class="game-result${film ? ' game-result--film' : ''}"`)
            .replace(/\{\{ \$id \}\}/g, id)
            .replace(/\{\{ \$eyebrow \}\}/, () => translate(eyebrow))
            .replace(/\{\{ \$(actions|links|offer|notice) \}\}/g, (match, name) => slot(body, name));
    });

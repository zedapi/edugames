import { fitsTeams } from './layout.js';

export const RULES_KEY = 'edugames:grouping:rules';
export const DEFAULT_RULES = Object.freeze({ check: 'now', time: 0, hearts: 0, teams: 1 });

const ALLOWED = { check: ['now', 'end'], time: [0, 1, 2, 3], hearts: [0, 3], teams: [1, 2] };

export function cleanRules(value) {
    const given = value !== null && typeof value === 'object' ? value : {};

    return Object.fromEntries(Object.entries(ALLOWED).map(([key, allowed]) => [key, allowed.includes(given[key]) ? given[key] : DEFAULT_RULES[key]]));
}

export function readRules(storage) {
    try {
        return cleanRules(JSON.parse(storage().getItem(RULES_KEY)));
    } catch {
        return { ...DEFAULT_RULES };
    }
}

export function saveRules(storage, rules) {
    try {
        storage().setItem(RULES_KEY, JSON.stringify(cleanRules(rules)));
    } catch {
        return false;
    }

    return true;
}

export function rulesInForce(rules, { groups, width, height }) {
    const kept = cleanRules(rules);

    return {
        ...kept,
        hearts: kept.check === 'now' ? kept.hearts : 0,
        teams: fitsTeams(groups, width, height) ? kept.teams : 1,
    };
}

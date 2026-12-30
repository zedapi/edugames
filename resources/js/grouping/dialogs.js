import { cleanRules, readRules, rulesInForce, saveRules } from './rules.js';

const storage = () => window.localStorage;
const tell = (name, detail) => window.dispatchEvent(new CustomEvent(`grouping:${name}`, { detail }));

export const storedRules = () => readRules(storage);

let dressed = null;

export const dress = () => {
    dressed ??= Promise.all([import('./lists.js'), import('../../css/grouping-dialogs.css')]).then(([lists]) => lists).catch(() => {
        dressed = null;

        return null;
    });

    return dressed;
};

export const openDialog = (name) => dress().then(() => tell('open', name));

export const closeDialog = () => tell('open', '');

export const groupingDialogs = (groups) => ({
    shown: '',
    rules: storedRules(),
    room: 0,

    init() {
        window.addEventListener('grouping:open', ({ detail }) => {
            this.shown = detail;
        });
        window.addEventListener('resize', () => {
            this.room += 1;
        });
        this.$watch('shown', (name) => tell('window', name !== ''));
    },

    leave() {
        this.shown = '';
    },

    force(change = {}) {
        void this.room;

        return rulesInForce({ ...this.rules, ...change }, { groups, width: window.innerWidth, height: window.innerHeight });
    },

    allows(row, value) {
        return this.force({ [row]: value })[row] === value;
    },

    chosen(row, value) {
        return this.force()[row] === value;
    },

    choose(row, value) {
        if (! this.allows(row, value)) return;

        this.rules = cleanRules({ ...this.rules, [row]: value });
        saveRules(storage, this.rules);
        tell('rules', { ...this.rules });
    },

    answer(name) {
        this.leave();
        tell('answer', name);
    },
});

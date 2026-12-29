import { cleanRules, readRules, rulesInForce, saveRules } from './rules.js';

const storage = () => window.localStorage;
const tell = (name, detail) => window.dispatchEvent(new CustomEvent(`grouping:${name}`, { detail }));

export const storedRules = () => readRules(storage);

export const openDialog = (name) => tell('open', name);

export const groupingDialogs = (groups) => ({
    open: '',
    rules: storedRules(),
    room: 0,

    init() {
        window.addEventListener('grouping:open', ({ detail }) => {
            this.open = detail;
        });
        window.addEventListener('resize', () => {
            this.room += 1;
        });
        this.$watch('open', (open) => tell('window', open !== ''));
    },

    close() {
        this.open = '';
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
        this.close();
        tell('answer', name);
    },
});

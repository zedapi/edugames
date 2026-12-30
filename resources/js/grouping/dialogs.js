import { cleanRules, readRules, rulesInForce, saveRules } from './rules.js';
import lateStyles from '../../css/grouping-dialogs.css?url';

const LATE_MS = 2000;
const storage = () => window.localStorage;
const tell = (name, detail) => window.dispatchEvent(new CustomEvent(`grouping:${name}`, { detail }));

export const storedRules = () => readRules(storage);

const plain = (is) => document.documentElement.classList.toggle('gg-plain', is);

let dressed = null;
let asked = 0;

export const dress = () => {
    dressed ??= new Promise((done) => {
        const link = document.createElement('link');
        const settle = (is) => {
            window.clearTimeout(timer);
            plain(is);
            done();
        };
        const timer = window.setTimeout(() => settle(true), LATE_MS);

        link.addEventListener('load', () => settle(false));
        link.addEventListener('error', () => {
            link.remove();
            dressed = null;
            settle(true);
        });
        link.rel = 'stylesheet';
        link.href = lateStyles;
        document.head.append(link);
    });

    return dressed;
};

export const openDialog = async (name, wanted) => {
    asked += 1;

    const mine = asked;

    await dress();
    if (mine === asked && wanted()) tell('open', name);
};

export const closeDialog = () => {
    asked += 1;
    tell('open', '');
};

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

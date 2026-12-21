import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
const start = source.indexOf('window.gameHubFilter = (config = {}) => ({');
const end = source.indexOf('\n});', start) + '\n});'.length;

assert.ok(start > 0 && end > start, 'gameHubFilter was not found in app.js');

const context = { window: {} };
vm.createContext(context);
vm.runInContext(source.slice(start, end), context);

const factory = context.window.gameHubFilter;

const grades = [
    { id: '1', name: '1-sinf' },
    { id: '3', name: '3-sinf' },
];

const labels = { allGrades: 'Barcha sinflar', gradeOther: 'Boshqa', allLanguages: 'Barcha tillar' };

describe('gameHubFilter grade options', () => {
    it('offers the Other level to a hub that reads it', () => {
        const filter = factory({ grades, labels });
        const values = filter.optionsFor('grade').map((option) => option.value);

        assert.equal(values.join('|'), '|1|3|other');
    });

    it('leaves the Other level out when the hub is told not to offer it', () => {
        const filter = factory({ grades, labels, allowGradeOther: false });
        const values = filter.optionsFor('grade').map((option) => option.value);

        assert.equal(values.join('|'), '|1|3');
    });
});

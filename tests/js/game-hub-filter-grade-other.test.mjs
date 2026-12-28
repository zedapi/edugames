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

describe('gameHubFilter subject after a grade', () => {
    const subjects = [
        { id: 'ona_tili', name: 'Ona tili', grade_ids: [1, 3] },
        { id: 'matematika', name: 'Matematika', grade_ids: [3] },
    ];

    it('drops the subject of a hub with every new grade', () => {
        const filter = factory({ grades, subjects, labels, grade: '1', subject: 'ona_tili' });

        filter.pickGrade('3');
        assert.equal(filter.subject, '');
        filter.pickSubject('ona_tili');
        filter.pickGrade('1');
        assert.equal(filter.subject, '');
    });

    it('keeps a subject that came without a grade until another subject is chosen', () => {
        const filter = factory({ grades, subjects, labels, waitingSubject: 'matematika' });

        assert.equal(filter.subject, '');
        filter.pickGrade('1');
        assert.equal(filter.subject, '');
        filter.pickGrade('3');
        assert.equal(filter.subject, 'matematika');
        filter.pickSubject('ona_tili');
        filter.pickGrade('1');
        assert.equal(filter.subject, '');
    });
});

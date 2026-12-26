import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/lib/worker-qualifications.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const {
    qualificationDrafts,
    availableQualificationTypes,
    editQualificationDrafts,
} = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const skills = [
    {
        qualification_id: 'one',
        net_type_id: 'net-one',
        type_name: 'First NET',
        weekly_capacity: 30,
        status: 'qualified',
        net_type_status: 'active',
    },
    {
        qualification_id: 'two',
        net_type_id: 'net-two',
        type_name: 'Second NET',
        weekly_capacity: 25,
        status: 'disqualified',
        net_type_status: 'inactive',
    },
];

void test('editing preserves the full current set and optimistic concurrency evidence', () => {
    assert.deepEqual(qualificationDrafts(skills), [
        {
            qualification_id: 'one',
            weekly_capacity: '30',
            status: 'qualified',
            expected_weekly_capacity: 30,
            expected_status: 'qualified',
        },
        {
            qualification_id: 'two',
            weekly_capacity: '25',
            status: 'disqualified',
            expected_weekly_capacity: 25,
            expected_status: 'disqualified',
        },
    ]);
});
void test('single-item editing changes only the selected qualification and retains concurrency evidence for every record', () => {
    const drafts = editQualificationDrafts(skills, 'one', {
        weekly_capacity: '35',
        status: 'disqualified',
    });
    assert.equal(drafts.length, 2);
    assert.equal(drafts[0].status, 'disqualified');
    assert.equal(drafts[0].weekly_capacity, '35');
    assert.equal(drafts[0].expected_status, 'qualified');
    assert.deepEqual(drafts[1], qualificationDrafts(skills)[1]);
    assert.equal(skills[0].status, 'qualified');
});

void test('disqualification preserves the qualification and capacity instead of deleting it', () => {
    const changed = editQualificationDrafts(skills, 'one', {
        weekly_capacity: '30',
        status: 'disqualified',
    });
    assert.equal(changed.length, skills.length);
    assert.equal(changed[0].qualification_id, skills[0].qualification_id);
    assert.equal(changed[0].weekly_capacity, String(skills[0].weekly_capacity));
    assert.equal(changed[0].status, 'disqualified');
    assert.equal(changed[0].expected_status, 'qualified');
    assert.equal(skills[0].status, 'qualified');
});

void test('editing a missing qualification is rejected rather than modifying another record', () => {
    assert.throws(
        () =>
            editQualificationDrafts(skills, 'missing', {
                weekly_capacity: '20',
                status: 'qualified',
            }),
        /no longer available/,
    );
});
void test('existing qualified and disqualified NET types cannot be added twice', () => {
    const types = [
        { net_type_id: 'net-one', type_name: 'First NET' },
        { net_type_id: 'net-two', type_name: 'Second NET' },
        { net_type_id: 'net-three', type_name: 'Third NET' },
    ];
    assert.deepEqual(availableQualificationTypes(types, skills), [types[2]]);
});
void test('empty qualification sets support the first addition', () => {
    assert.deepEqual(qualificationDrafts([]), []);
    const types = [{ net_type_id: 'net-one', type_name: 'First NET' }];
    assert.deepEqual(availableQualificationTypes(types, []), types);
});

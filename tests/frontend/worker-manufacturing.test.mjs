import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
const source = await readFile(
    new URL('../../resources/js/lib/worker-manufacturing.ts', import.meta.url),
    'utf8',
);
const code = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const {
    emptySections,
    sectionKeys,
    sectionOverall,
    initialSections,
    manufacturingState,
    stageTarget,
    stageState,
    manufacturingMessage,
    manufacturingNextStep,
} = await import(
    `data:text/javascript;base64,${Buffer.from(code).toString('base64')}`
);

test('manufacturing completion does not imply Supervisor verification or a custody transfer', () => {
    const net = {
        status: 'completed',
        progress_percent: 100,
        problems: [],
        next_step: 'Awaiting Driver Collection',
    };
    assert.equal(
        manufacturingMessage(net),
        'Manufacturing Completed — Awaiting Driver Collection',
    );
    assert.equal(
        manufacturingMessage({ ...net, next_step: 'In Transit to Company' }),
        'Manufacturing Completed — In Transit to Company',
    );
    assert.equal(
        manufacturingMessage({
            ...net,
            next_step: 'Awaiting Supervisor Verification',
        }),
        'Manufacturing Completed — Awaiting Supervisor Verification',
    );
    assert.equal(
        manufacturingNextStep({ ...net, next_step: undefined }),
        'Collection/Return Confirmation Requires Review',
    );
    assert.equal(net.status, 'completed');
    assert.equal(net.progress_percent, 100);
});

test('open manufacturing problems preserve sixty percent and display inspection instead of completion', () => {
    const net = {
        status: 'in_progress',
        progress_percent: 60,
        problems: [{ description: 'Torn mesh', status: 'open' }],
        next_step: 'Awaiting Supervisor Inspection',
    };
    assert.equal(
        manufacturingMessage(net),
        'Manufacturing Problem Reported — Awaiting Supervisor Inspection',
    );
    assert.equal(net.progress_percent, 60);
    assert.equal(
        manufacturingNextStep({
            ...net,
            problems: [],
            next_step: 'Continue Manufacturing',
        }),
        'Continue Manufacturing',
    );
    assert.equal(
        manufacturingMessage({
            ...net,
            status: 'cancelled',
            next_step: 'Cancelled',
        }),
        'Cancelled',
    );
});

test('five sequential stages support exact twenty-percent increments and batched targets', () => {
    assert.deepEqual(sectionKeys, ['top', 'left', 'back', 'right', 'bottom']);
    for (let count = 0; count <= 5; count++)
        assert.equal(
            sectionOverall(stageTarget(emptySections(), count)),
            count * 20,
        );
    const saved = stageTarget(emptySections(), 1);
    const target = stageTarget(saved, 3);
    assert.deepEqual(target, {
        top: 100,
        left: 100,
        back: 100,
        right: 0,
        bottom: 0,
    });
    assert.equal(sectionOverall(target), 60);
    assert.deepEqual(stageTarget(saved, 0), saved);
});
test('gaps and arbitrary section percentages are rejected', () => {
    for (const values of [
        { ...emptySections(), bottom: 100 },
        { ...emptySections(), top: 100, back: 100 },
        ...[15, 35, 75].map((top) => ({ ...emptySections(), top })),
    ])
        assert.throws(() => sectionOverall(values), RangeError);
});
test('saved green, newly selected navy and unfinished neutral are distinct', () => {
    const saved = stageTarget(emptySections(), 1),
        draft = stageTarget(saved, 3);
    assert.equal(stageState(saved, draft, 'top'), 'saved');
    assert.equal(stageState(saved, draft, 'left'), 'selected');
    assert.equal(stageState(saved, draft, 'back'), 'selected');
    assert.equal(stageState(saved, draft, 'right'), 'not_completed');
    assert.equal(stageState(saved, draft, 'bottom'), 'not_completed');
});
test('legacy non-sequential and unknown section data is preserved without fictional reconstruction', () => {
    assert.equal(
        initialSections({ sections: null, progress_percent: 40 }),
        null,
    );
    assert.equal(
        initialSections({ sections: null, progress_percent: 100 }),
        null,
    );
    assert.deepEqual(
        initialSections({ sections: null, progress_percent: 0 }),
        emptySections(),
    );
    const old = { ...emptySections(), right: 70 };
    assert.equal(
        initialSections({ sections: old, progress_percent: 14 }),
        null,
    );
    assert.equal(old.right, 70);
    const saved = stageTarget(emptySections(), 2),
        copy = initialSections({ sections: saved, progress_percent: 40 });
    assert.deepEqual(copy, saved);
    copy.back = 100;
    assert.equal(saved.back, 0);
});
test('received zero percent appears Not Started and problems/terminal decisions remain distinct', () => {
    const net = { status: 'in_progress', progress_percent: 0, problems: [] };
    assert.equal(manufacturingState(net), 'Not Started');
    assert.equal(
        manufacturingState({ ...net, progress_percent: 20 }),
        'In Progress',
    );
    assert.equal(
        manufacturingState({ ...net, problems: [{ description: 'Problem' }] }),
        'Problem Reported',
    );
    assert.equal(
        manufacturingState({ ...net, status: 'cancelled' }),
        'Cancelled',
    );
    assert.equal(
        manufacturingState({ ...net, status: 'not_manufactured' }),
        'Not Manufactured',
    );
    assert.equal(
        manufacturingState({
            ...net,
            status: 'completed',
            progress_percent: 100,
        }),
        'Completed',
    );
});

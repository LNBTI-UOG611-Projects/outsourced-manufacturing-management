import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/lib/worker-stock-custody.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { workerStockState } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const empty = {
    withWorker: 0,
    awaitingWorker: 0,
    notReceived: 0,
    needsReview: 0,
};

test('allocated or Company-verified NETs do not imply Worker ownership', () => {
    assert.deepEqual(
        workerStockState({
            ...empty,
            companyReceived: 25,
            planned_quantity: 25,
        }),
        {
            current: 'Awaiting Delivery',
            next: 'Driver Handover',
            tone: 'pending',
        },
    );
});
test('pending Worker verification takes priority over already-held NETs', () => {
    const state = workerStockState({
        ...empty,
        withWorker: 2,
        awaitingWorker: 1,
    });
    assert.equal(state.current, 'Pending Verification');
    assert.equal(state.next, 'Verify Receipt');
});
test('independently held NETs are With Worker even with a Company shortage', () => {
    const state = workerStockState({
        ...empty,
        withWorker: 24,
        planned_quantity: 25,
    });
    assert.equal(state.current, 'With Worker');
    assert.equal(state.next, 'Manufacturing');
});
test('finalized partial and zero receipts retain accurate missing states', () => {
    assert.equal(
        workerStockState({ ...empty, withWorker: 24, notReceived: 1 }).current,
        'Partial Receipt',
    );
    assert.equal(
        workerStockState({ ...empty, withWorker: 24, notReceived: 1 }).next,
        'Driver Handover',
    );
    assert.equal(
        workerStockState({ ...empty, notReceived: 25 }).current,
        'No NETs Received',
    );
});
test('inconsistent custody never presents verified ownership as the main state', () => {
    assert.equal(
        workerStockState({ ...empty, withWorker: 25, needsReview: 1 }).current,
        'Custody Needs Review',
    );
});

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

await test('allocated or Company-verified NETs do not imply Worker ownership', () => {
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
await test('pending Worker verification takes priority over already-held NETs', () => {
    const state = workerStockState({
        ...empty,
        withWorker: 2,
        awaitingWorker: 1,
    });
    assert.equal(state.current, 'Pending Verification');
    assert.equal(state.next, 'Verify Receipt');
});
await test('independently held NETs are With Worker even with a Company shortage', () => {
    const state = workerStockState({
        ...empty,
        withWorker: 24,
        planned_quantity: 25,
    });
    assert.equal(state.current, 'With Worker');
    assert.equal(state.next, 'Manufacturing');
});
await test('finalized partial and zero receipts retain accurate missing states', () => {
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
await test('inconsistent custody never presents verified ownership as the main state', () => {
    assert.equal(
        workerStockState({ ...empty, withWorker: 25, needsReview: 1 }).current,
        'Custody Needs Review',
    );
});

await test('previous Worker-held stock is collection-ready without inventing a collection offer', () => {
    const card = {
        ...empty,
        withWorker: 25,
        received: 25,
        isPreviousWeek: true,
    };
    assert.equal(workerStockState(card).current, 'Awaiting Driver Collection');
    assert.equal(workerStockState(card).next, 'Await Driver Arrival');
    assert.equal(
        workerStockState({
            ...card,
            collection: { ready: false, eligible: [{}] },
        }).next,
        'Prepare Collection',
    );
    assert.equal(
        workerStockState({ ...card, collection: { ready: true, eligible: [] } })
            .next,
        'Collection Finalized',
    );
    assert.equal(card.withWorker, 25);
});

await test('pending outgoing verification retains Worker custody and takes priority over collection readiness', () => {
    const card = {
        ...empty,
        withWorker: 25,
        received: 25,
        pendingDriver: 25,
        isPreviousWeek: true,
    };
    assert.equal(workerStockState(card).current, 'Pending Driver Verification');
    assert.equal(card.withWorker, 25);
});

await test('partial and complete Driver-confirmed collections have distinct states', () => {
    assert.equal(
        workerStockState({
            ...empty,
            withWorker: 1,
            collected: 24,
            withDriver: 24,
        }).current,
        'Partially Collected',
    );
    assert.equal(
        workerStockState({ ...empty, collected: 25, withDriver: 25 }).current,
        'Collected by Driver',
    );
    assert.equal(
        workerStockState({ ...empty, collected: 25, atCompany: 25 }).current,
        'With Company',
    );
});

await test('current completed NETs are awaiting collection while future unreceived stock is awaiting delivery', () => {
    assert.equal(
        workerStockState({
            ...empty,
            withWorker: 25,
            manufacturing: { completed: 25, verified: 0 },
        }).current,
        'Awaiting Driver Collection',
    );
    assert.equal(
        workerStockState({ ...empty, isPreviousWeek: false }).current,
        'Awaiting Delivery',
    );
});

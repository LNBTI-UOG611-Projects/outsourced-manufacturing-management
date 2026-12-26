import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
const source = await readFile(
    new URL('../../resources/js/lib/collection-status.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { collectionStatus } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const base = {
    stock_id: 'stock',
    pendingOffers: [],
    ready: false,
    held: 25,
    collected: 0,
};
await test('no previous stock requires no fabricated collection', () =>
    assert.equal(
        collectionStatus({ ...base, stock_id: null }),
        'No Collection Required',
    ));
await test('Worker offer remains pending rather than becoming Driver custody', () =>
    assert.equal(
        collectionStatus({ ...base, pendingOffers: [{}] }),
        'Awaiting Driver Verification',
    ));
await test('unaccounted previous stock remains awaiting collection', () =>
    assert.equal(collectionStatus(base), 'Awaiting Collection'));
await test('full independent collection is finalized', () =>
    assert.equal(
        collectionStatus({ ...base, ready: true, held: 0, collected: 25 }),
        'Collection Finalized',
    ));
await test('finalized partial collection preserves the Worker remainder', () =>
    assert.equal(
        collectionStatus({ ...base, ready: true, held: 1, collected: 24 }),
        'Partial Collection',
    ));
await test('a finalized zero receipt never implies any NET was collected', () =>
    assert.equal(
        collectionStatus({ ...base, ready: true }),
        'No NETs Collected',
    ));

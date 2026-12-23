import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
const source = await readFile(
    new URL('../../resources/js/lib/driver-handovers.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { driverHandoverStatus, deliveryDate } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const base = {
    total: 10,
    received: 0,
    missing: 10,
    delivered: 0,
    awaitingWorker: 0,
    pendingOffers: [],
};
test('sender offer is pending, not verified receipt', () =>
    assert.equal(
        driverHandoverStatus({ ...base, pendingOffers: [{}] }, 'receive'),
        'Pending Verification',
    ));
test('partial receipt preserves missing NETs', () =>
    assert.equal(
        driverHandoverStatus({ ...base, received: 6, missing: 4 }, 'receive'),
        'Partially Received',
    ));
test('full verified receipt is received', () =>
    assert.equal(
        driverHandoverStatus({ ...base, received: 10, missing: 0 }, 'receive'),
        'Received',
    ));
test('Driver offer cannot mark NETs delivered before Worker confirmation', () =>
    assert.equal(
        driverHandoverStatus(
            { ...base, received: 10, missing: 0, awaitingWorker: 10 },
            'deliver',
        ),
        'Pending Verification',
    ));
test('confirmed Worker custody can display delivered', () =>
    assert.equal(
        driverHandoverStatus(
            { ...base, received: 10, missing: 0, delivered: 10 },
            'receive',
        ),
        'Delivered',
    ));
test('failed receipt is not falsely shown as pending verification', () =>
    assert.equal(driverHandoverStatus(base, 'receive'), 'Not Received'));
test('delivery dates are stable in Sri Lankan business time', () =>
    assert.equal(deliveryDate('2026-12-23'), '23 Dec 2026'));

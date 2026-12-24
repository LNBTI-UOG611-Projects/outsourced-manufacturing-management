import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/lib/custody-history.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { custodyStateLabel, receiptOutcome, receiptStageLabel } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const counts = { company: 0, driver: 0, worker: 25, pending: 0, review: 0 };
const receipt = {
    type: 'driver_to_worker',
    status: 'completed',
    confirmed_at: '2026-12-24T08:00:00Z',
    offered: 25,
    received: 25,
    not_received: 0,
};

test('verified ownership shows Company Driver and Worker distinctly', () => {
    assert.equal(custodyStateLabel(counts, 'With Worker'), 'With Worker');
    assert.equal(
        custodyStateLabel({ ...counts, worker: 0, driver: 25 }, 'With Driver'),
        'With Driver',
    );
    assert.equal(
        custodyStateLabel({ ...counts, worker: 0, company: 25 }, 'At Company'),
        'With Company',
    );
});
test('partial Worker delivery distinguishes Driver responsibility and Company shortages', () => {
    assert.equal(
        custodyStateLabel(
            { ...counts, worker: 24, driver: 1 },
            'Mixed Custody',
        ),
        'Partial / Worker',
    );
    assert.equal(
        custodyStateLabel(
            { ...counts, worker: 24, company: 1 },
            'Partial Receipt / Mixed Custody',
        ),
        'Partial / Worker',
    );
    assert.equal(
        custodyStateLabel(
            { ...counts, worker: 0, driver: 24, company: 1 },
            'Mixed Custody',
        ),
        'Partial / Driver',
    );
});
test('pending and reviewed evidence never implies verified ownership', () => {
    assert.equal(
        custodyStateLabel(
            { ...counts, worker: 0, driver: 25, pending: 25 },
            'Pending Worker Confirmation',
        ),
        'Pending Verification',
    );
    assert.equal(
        custodyStateLabel({ ...counts, review: 1 }, 'Needs Review'),
        'Needs Review',
    );
    assert.equal(
        custodyStateLabel(
            { ...counts, worker: 0, driver: 25 },
            'Mixed Custody',
        ),
        'Mixed Custody',
    );
});
test('receipt outcomes distinguish full partial none and pending verification', () => {
    assert.equal(receiptOutcome(receipt), 'Full Receipt');
    assert.equal(
        receiptOutcome({
            ...receipt,
            status: 'partial',
            received: 24,
            not_received: 1,
        }),
        'Partial Receipt',
    );
    assert.equal(
        receiptOutcome({
            ...receipt,
            status: 'failed',
            received: 0,
            not_received: 25,
        }),
        'No NETs Received',
    );
    assert.equal(
        receiptOutcome({ ...receipt, status: 'pending', confirmed_at: null }),
        'Pending Verification',
    );
    assert.equal(
        receiptOutcome({ ...receipt, confirmed_at: null }),
        'Needs Review',
    );
});
test('Company receipt does not imply Worker verification', () => {
    const company = { ...receipt, type: 'company_to_driver' };
    assert.equal(
        receiptStageLabel([company], 'driver_to_worker'),
        'Not offered',
    );
    assert.match(
        receiptStageLabel([company], 'company_to_driver'),
        /Full Receipt/,
    );
    assert.equal(
        receiptStageLabel(
            [company, { ...receipt, status: 'pending', confirmed_at: null }],
            'driver_to_worker',
        ),
        'Pending Verification',
    );
});
test('incomplete accounting is marked for review', () => {
    assert.equal(receiptOutcome({ ...receipt, received: 24 }), 'Needs Review');
    assert.equal(
        receiptStageLabel([{ ...receipt, received: 24 }], 'driver_to_worker'),
        'Needs Review',
    );
});

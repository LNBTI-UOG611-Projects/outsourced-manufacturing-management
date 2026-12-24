import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/lib/worker-net-offer.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { workerOfferLines } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const eligible = Array.from({ length: 25 }, (_, n) => ({
    item_id: `net-${n + 1}`,
    eligible: true,
}));

test('empty and cleared selection offer no NETs', () => {
    assert.deepEqual(workerOfferLines(eligible, []), []);
});

test('partial selection submits only the 24 checked NETs', () => {
    const selected = eligible.slice(0, 24).map((item) => item.item_id);
    const lines = workerOfferLines(eligible, selected);
    assert.equal(lines.length, 24);
    assert.deepEqual(
        lines.map((line) => line.item_id),
        selected,
    );
    assert.ok(lines.every((line) => line.outcome === 'transferred'));
    assert.ok(!lines.some((line) => line.item_id === 'net-25'));
});

test('Select All includes every eligible NET exactly once', () => {
    assert.equal(
        workerOfferLines(
            eligible,
            eligible.map((item) => item.item_id),
        ).length,
        25,
    );
    assert.deepEqual(
        workerOfferLines([eligible[0], eligible[0]], ['net-1', 'net-1']),
        [{ item_id: 'net-1', outcome: 'transferred' }],
    );
});

test('stale or ineligible selection never enters an offer payload', () => {
    assert.deepEqual(
        workerOfferLines(
            [...eligible, { item_id: 'not-held', eligible: false }],
            ['net-1', 'not-held', 'another-worker-net'],
        ),
        [{ item_id: 'net-1', outcome: 'transferred' }],
    );
});

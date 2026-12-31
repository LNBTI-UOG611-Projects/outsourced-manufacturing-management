import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL(
        '../../resources/js/lib/capacity-request-display.ts',
        import.meta.url,
    ),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const {
    capacityWeekPeriod,
    capacityRequestTime,
    canReviewCapacityRequest,
    capacitySliderValue,
    requestedCapacity,
} = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);

await test('capacity weeks use the shared exclusive boundary across the year transition', () => {
    assert.deepEqual(capacityWeekPeriod('2026-12-28'), {
        start: '2026-12-28',
        end: '2027-01-04',
    });
    assert.deepEqual(capacityWeekPeriod('2027-01-04'), {
        start: '2027-01-04',
        end: '2027-01-11',
    });
});

await test('submission and review times display in Sri Lanka', () => {
    assert.equal(
        capacityRequestTime('2026-12-30T06:30:00Z'),
        '30 Dec 2026, 12:00',
    );
});

await test('missing historical review time is never fabricated', () => {
    assert.equal(capacityRequestTime(null), 'Not recorded');
    assert.equal(capacityRequestTime('invalid'), 'Not recorded');
});

await test('only pending upcoming requests display review actions', () => {
    assert.equal(
        canReviewCapacityRequest('pending', '2027-01-04', '2027-01-04'),
        true,
    );
    for (const status of ['approved', 'rejected', 'cancelled'])
        assert.equal(
            canReviewCapacityRequest(status, '2027-01-04', '2027-01-04'),
            false,
        );
    assert.equal(
        canReviewCapacityRequest('pending', '2026-12-28', '2027-01-04'),
        false,
    );
    assert.equal(
        canReviewCapacityRequest('pending', '2027-01-11', '2027-01-04'),
        false,
    );
});

await test('slider selections stay within five to one hundred in five-percent steps', () => {
    for (let value = 5; value <= 100; value += 5) {
        assert.equal(capacitySliderValue(value), value);
        assert.equal(requestedCapacity(value, false), value.toFixed(2));
    }
    assert.equal(capacitySliderValue(0), 5);
    assert.equal(capacitySliderValue(105), 100);
    assert.equal(capacitySliderValue(23), 25);
    assert.equal(capacitySliderValue(Number.NaN), 100);
});

await test('unavailable submits zero without replacing the remembered slider value', () => {
    const selected = 70;
    assert.equal(requestedCapacity(selected, false), '70.00');
    assert.equal(requestedCapacity(selected, true), '0.00');
    assert.equal(requestedCapacity(selected, false), '70.00');
});

import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
const source = await readFile(
    new URL('../../resources/js/lib/driver-arrival.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { arrivalReadingEligible, locationDistance } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const now = Date.parse('2026-12-07T08:00:00+05:30');
const point = { latitude: 7.15, longitude: 80.05 };
const reading = {
    ...point,
    accuracy: 10,
    captured_at: new Date(now).toISOString(),
};
test('arrival preview needs an accurate fresh reading at the saved Worker location', () => {
    assert.equal(arrivalReadingEligible(reading, point, now), true);
    for (const change of [
        { accuracy: 51 },
        { accuracy: -1 },
        { latitude: 7.16 },
        { captured_at: new Date(now - 60001).toISOString() },
        { captured_at: new Date(now + 1).toISOString() },
    ])
        assert.equal(
            arrivalReadingEligible({ ...reading, ...change }, point, now),
            false,
        );
    assert.equal(arrivalReadingEligible(null, point, now), false);
    assert.equal(arrivalReadingEligible(reading, null, now), false);
});
test('arrival preview preserves inclusive operational limits', () => {
    assert.equal(
        arrivalReadingEligible(
            {
                ...reading,
                accuracy: 50,
                captured_at: new Date(now - 60000).toISOString(),
            },
            point,
            now,
        ),
        true,
    );
    assert.equal(locationDistance(point, point), 0);
    assert.ok(locationDistance(point, { ...point, latitude: 7.151 }) > 100);
});

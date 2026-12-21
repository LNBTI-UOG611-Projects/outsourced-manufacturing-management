import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL(
        '../../resources/js/lib/manufacturing-location.ts',
        import.meta.url,
    ),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { manufacturingPoint } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);

test('missing coordinates never become an automatic zero or default location', () => {
    for (const missing of [null, undefined, '', ' ', false, true, [], {}]) {
        assert.equal(manufacturingPoint(missing, 80.06), null);
        assert.equal(manufacturingPoint(7.15, missing), null);
    }
});

test('saved numeric strings reopen at the same valid coordinates', () => {
    assert.deepEqual(manufacturingPoint('7.154200', '80.061000'), {
        latitude: 7.1542,
        longitude: 80.061,
    });
});

test('out-of-range, non-numeric and non-finite positions cannot be confirmed', () => {
    for (const [latitude, longitude] of [
        [90.001, 80],
        [-90.001, 80],
        [7, 180.001],
        [7, -180.001],
        [NaN, 80],
        [7, Infinity],
        ['invalid', 80],
        [7, '-Infinity'],
    ]) {
        assert.equal(manufacturingPoint(latitude, longitude), null);
    }
});

test('explicit zero and boundary coordinates are valid rather than treated as missing', () => {
    assert.deepEqual(manufacturingPoint(0, 0), { latitude: 0, longitude: 0 });
    assert.deepEqual(manufacturingPoint(-90, 180), {
        latitude: -90,
        longitude: 180,
    });
});

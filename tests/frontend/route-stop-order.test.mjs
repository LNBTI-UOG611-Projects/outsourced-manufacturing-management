import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/lib/route-stop-order.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { moveRouteStop } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);

test('drag reordering preserves every Worker and does not change the original draft', () => {
    const original = ['a', 'b', 'c', 'd'];
    assert.deepEqual(moveRouteStop(original, 0, 3), ['b', 'c', 'd', 'a']);
    assert.deepEqual(original, ['a', 'b', 'c', 'd']);
});

test('up and down controls move the intended stop without duplicating Workers', () => {
    assert.deepEqual(moveRouteStop(['a', 'b', 'c'], 2, 1), ['a', 'c', 'b']);
    assert.deepEqual(moveRouteStop(['a', 'b', 'c'], 0, 1), ['b', 'a', 'c']);
});

test('invalid and boundary movements leave the stop order intact', () => {
    for (const [from, to] of [
        [-1, 0],
        [0, -1],
        [0, 3],
        [3, 0],
        [0, 0],
        [0.5, 1],
        [0, NaN],
    ]) {
        assert.deepEqual(moveRouteStop(['a', 'b', 'c'], from, to), [
            'a',
            'b',
            'c',
        ]);
    }
    assert.deepEqual(moveRouteStop([], 0, 1), []);
});

import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
const source = await readFile(
    new URL('../../resources/js/lib/driver-navigation.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const { driverNavigationHref, safeDriverSelection } = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const id = '11111111-1111-4111-8111-111111111111';
const stored = { assignment: id, week: 'all', week_start: '' };
test('Home never inherits route parameters and route links preserve only valid selection', () => {
    assert.equal(
        driverNavigationHref(
            '/driver/dashboard',
            '/driver/routes?assignment=' + id,
            stored,
        ),
        '/driver/dashboard',
    );
    const href = driverNavigationHref(
        '/driver/stock-route',
        '/driver/routes?week=current&assignment=' + id,
        stored,
    );
    const query = new URL(href, 'http://localhost').searchParams;
    assert.equal(query.get('week'), 'current');
    assert.equal(query.get('assignment'), id);
    assert.equal(query.has('stock'), false);
});
test('explicit clearing and Browser Back do not restore stale selection', () => {
    assert.equal(
        driverNavigationHref(
            '/driver/routes',
            '/driver/stock-route?week=all&assignment=',
            stored,
        ),
        '/driver/routes',
    );
    assert.equal(
        driverNavigationHref(
            '/driver/routes',
            '/driver/routes?week=previous&assignment=' +
                id +
                '&week_start=2026-12-14',
            stored,
        ).includes('week_start=2026-12-14'),
        true,
    );
    assert.equal(
        safeDriverSelection({ assignment: 'not-a-uuid', week: 'all' }),
        null,
    );
});
test('Map navigation retains its actual assignment without causing a restoration request', () => {
    const href = driverNavigationHref(
        '/driver/routes',
        '/driver/routes/' + id + '/map',
        stored,
    );
    assert.equal(
        new URL(href, 'http://localhost').searchParams.get('assignment'),
        id,
    );
});

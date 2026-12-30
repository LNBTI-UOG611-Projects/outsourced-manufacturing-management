import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

const source = await readFile(
    new URL('../../resources/js/lib/weekly-route-plan.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const {
    routeCoverage,
    routeSavePayload,
    saveRoutePlan,
    weeklyQuantityBatch,
    routeStopsCoveredOnce,
    assignRouteStop,
    reorderRouteStop,
    moveRouteStop,
} = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);

test('all Workers need valid quantities before one complete quantity batch can be confirmed', () => {
    const workers = ['w1', 'w2'].map((user_id) => ({
        user_id,
        nets: [{ net_type_id: 'n1', remaining: 20 }],
    }));
    assert.equal(
        weeklyQuantityBatch(
            workers,
            [],
            { w1: { net: 'n1', quantity: '10' } },
            100,
        ),
        null,
    );
    for (const quantity of ['0', '21', '2.5', '-1', '']) {
        assert.equal(
            weeklyQuantityBatch(
                workers,
                [],
                {
                    w1: { net: 'n1', quantity: '10' },
                    w2: { net: 'n1', quantity },
                },
                100,
            ),
            null,
        );
    }
    const inputs = {
        w1: { net: 'n1', quantity: '10' },
        w2: { net: 'n1', quantity: '15' },
    };
    const batch = weeklyQuantityBatch(workers, [], inputs, 100);
    assert.deepEqual(batch, [
        {
            outside_worker_id: 'w1',
            net_type_id: 'n1',
            planned_quantity: 10,
            stock_id: null,
        },
        {
            outside_worker_id: 'w2',
            net_type_id: 'n1',
            planned_quantity: 15,
            stock_id: null,
        },
    ]);
    assert.equal(weeklyQuantityBatch(workers, [], inputs, 12), null);
    assert.equal(weeklyQuantityBatch([], [], {}, 100), null);
});

test('quantity batching reuses versioned planned stocks and refuses stocks with assigned NETs', () => {
    const worker = {
        user_id: 'w1',
        nets: [{ net_type_id: 'n1', remaining: 0 }],
    };
    const stock = {
        stock_id: 's1',
        outside_worker_id: 'w1',
        net_type_id: 'n1',
        planned_quantity: 20,
        week_start_date: '2026-12-28',
        status: 'planned',
        item_count: 0,
    };
    const batch = weeklyQuantityBatch([worker], [stock], {}, 100);
    assert.equal(batch[0].stock_id, 's1');
    assert.deepEqual(batch[0].expected, {
        outside_worker_id: 'w1',
        net_type_id: 'n1',
        planned_quantity: 20,
        week_start_date: '2026-12-28',
    });
    assert.equal(
        weeklyQuantityBatch([worker], [{ ...stock, item_count: 20 }], {}, 100),
        null,
    );
    assert.equal(
        weeklyQuantityBatch(
            [worker],
            [{ ...stock, status: 'nets_assigned' }],
            {},
            100,
        ),
        null,
    );
});

test('quantity batching respects the effective remaining capacity supplied for an approved percentage request', () => {
    const worker = {
        user_id: 'w1',
        nets: [{ net_type_id: 'n1', remaining: 21 }],
    };

    assert.equal(
        weeklyQuantityBatch(
            [worker],
            [],
            { w1: { net: 'n1', quantity: '22' } },
            100,
        ),
        null,
    );
    assert.equal(
        weeklyQuantityBatch(
            [worker],
            [],
            { w1: { net: 'n1', quantity: '21' } },
            100,
        )[0].planned_quantity,
        21,
    );
});
const draft = (key, worker) => ({
    key,
    route_name: key,
    name_automatic: false,
    driver_id: `driver-${key}`,
    worker_ids: [worker],
});

test('stop moves and reorders preserve exact coverage without emptying a route', () => {
    const routes = [
        { ...draft('r1', 'w1'), worker_ids: ['w1', 'w2'] },
        draft('r2', 'w3'),
    ];
    assert.equal(routeStopsCoveredOnce(routes, ['w1', 'w2', 'w3']), true);
    const moved = moveRouteStop(routes, 'r1', 'r2', 'w2', 0);
    assert.deepEqual(
        moved.map((route) => route.worker_ids),
        [['w1'], ['w2', 'w3']],
    );
    assert.deepEqual(reorderRouteStop(moved, 'r2', 0, 1)[1].worker_ids, [
        'w3',
        'w2',
    ]);
    assert.equal(routeStopsCoveredOnce(moved, ['w1', 'w2', 'w3']), true);
    assert.deepEqual(routes[0].worker_ids, ['w1', 'w2']);
    assert.throws(
        () => moveRouteStop(moved, 'r1', 'r2', 'w1', 0),
        /different editable routes/,
    );
    assert.equal(
        routeStopsCoveredOnce(
            [{ ...draft('r1', 'w1'), worker_ids: ['w1', 'w1'] }],
            ['w1', 'w2'],
        ),
        false,
    );
});

test('manual assignment adds only uncovered eligible Workers to one route', () => {
    const routes = [
        { ...draft('r1', 'w1'), worker_ids: [] },
        { ...draft('r2', 'w2'), worker_ids: [] },
    ];

    const first = assignRouteStop(routes, 'r1', 'w1', ['w1', 'w2']);
    const complete = assignRouteStop(first, 'r2', 'w2', ['w1', 'w2']);

    assert.deepEqual(
        complete.map((route) => route.worker_ids),
        [['w1'], ['w2']],
    );
    assert.equal(routeStopsCoveredOnce(complete, ['w1', 'w2']), true);
    assert.deepEqual(
        routes.map((route) => route.worker_ids),
        [[], []],
    );
    assert.throws(
        () => assignRouteStop(first, 'r2', 'w1', ['w1', 'w2']),
        /unassigned eligible/,
    );
    assert.throws(
        () => assignRouteStop(first, 'r2', 'locked', ['w1', 'w2']),
        /unassigned eligible/,
    );
    assert.throws(
        () => assignRouteStop(first, 'missing', 'w2', ['w1', 'w2']),
        /editable route/,
    );
});

test('multiple route coverage counts every Worker stock exactly once and tracks remaining quantities', () => {
    assert.deepEqual(
        routeCoverage([draft('r1', 'w1'), draft('r2', 'w2')], {
            w1: 20,
            w2: 30,
            w3: 25,
        }),
        { workers: ['w1', 'w2'], total: 50, remaining: 25 },
    );
    assert.throws(
        () => routeCoverage([draft('r1', 'w1'), draft('r2', 'w1')], { w1: 20 }),
        /two routes/,
    );
});
test('route save payload preserves schedule and order and never approves or generates NETs', () => {
    const payload = routeSavePayload(
        {
            ...draft('r1', 'w2'),
            worker_ids: ['w2', 'w1'],
            saved_id: 'not-an-input',
        },
        '2026-12-28',
    );
    assert.deepEqual(payload, {
        route_name: 'r1',
        name_automatic: false,
        worker_ids: ['w2', 'w1'],
        driver_id: 'driver-r1',
        schedule_date: '2026-12-28',
    });
    assert.deepEqual(
        routeSavePayload(
            {
                ...draft('r1', 'w1'),
                assignment_id: 'existing',
                expected: { route: '1', assignment: '2' },
            },
            '2026-12-28',
        ).expected,
        { route: '1', assignment: '2' },
    );
});

test('reviewed route saves include selected vehicle and only that routes stock versions', () => {
    const payload = routeSavePayload(
        {
            ...draft('r1', 'w1'),
            vehicle_id: 'v1',
            stock_expected: [
                { outside_worker_id: 'w1', stock_id: 's1', version: '42' },
                { outside_worker_id: 'w2', stock_id: 's2', version: '43' },
            ],
        },
        '2026-12-28',
    );
    assert.equal(payload.expected_vehicle_id, 'v1');
    assert.deepEqual(payload.stock_expected, [
        { outside_worker_id: 'w1', stock_id: 's1', version: '42' },
    ]);
    assert.equal('status' in payload, false);
    assert.equal('confirmed' in payload, false);
});
test('batch failure preserves successful routes and retry submits only the failed route', async () => {
    const routes = [draft('r1', 'w1'), draft('r2', 'w2')];
    const calls = [];
    const saved = (key, id) => {
        routes.find((entry) => entry.key === key).saved_id = id;
    };
    await assert.rejects(
        saveRoutePlan(
            routes,
            async (entry) => {
                calls.push(entry.key);
                if (entry.key === 'r2') throw new Error('validation');
                return 'assignment-r1';
            },
            saved,
        ),
        /validation/,
    );
    assert.equal(routes[0].saved_id, 'assignment-r1');
    await saveRoutePlan(
        routes,
        async (entry) => {
            calls.push(entry.key);
            return 'assignment-r2';
        },
        saved,
    );
    assert.deepEqual(calls, ['r1', 'r2', 'r2']);
});
test('an interrupted save with an unknown outcome cannot silently be resubmitted', async () => {
    let writes = 0;
    await assert.rejects(
        saveRoutePlan(
            [{ ...draft('r1', 'w1'), uncertain: true }],
            async () => {
                writes++;
                return 'wrong';
            },
            () => {},
        ),
        /unknown outcome/,
    );
    assert.equal(writes, 0);
});

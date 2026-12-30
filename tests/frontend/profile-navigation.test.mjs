import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { Script } from 'node:vm';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import ts from 'typescript';

const require = createRequire(import.meta.url);
const icons = await import(
    pathToFileURL(require.resolve('lucide-react')).href.replace(
        '/cjs/',
        '/esm/',
    )
);
const avatar = await import(
    pathToFileURL(require.resolve('@radix-ui/react-avatar')).href.replace(
        '/index.js',
        '/index.mjs',
    )
);
const root = fileURLToPath(new URL('../../resources/js/', import.meta.url));
const cache = new Map();
let currentRole = 'supervisor';
const page = () => ({
    url: '/settings/profile?test=active',
    props: {
        auth: {
            user: {
                name: 'Synthetic Viewer',
                email: 'viewer@example.test',
                role: currentRole,
                profile_pic: null,
            },
        },
    },
});

function load(path) {
    const filename = [
        path,
        `${path}.ts`,
        `${path}.tsx`,
        resolve(path, 'index.ts'),
    ].find((candidate) => existsSync(candidate) && /\.tsx?$/.test(candidate));
    if (!filename) throw new Error(`Cannot resolve ${path}`);
    if (cache.has(filename)) return cache.get(filename).exports;
    const module = { exports: {} };
    cache.set(filename, module);
    const compiled = ts.transpileModule(readFileSync(filename, 'utf8'), {
        compilerOptions: {
            module: ts.ModuleKind.CommonJS,
            jsx: ts.JsxEmit.ReactJSX,
        },
    }).outputText;
    function dependency(specifier) {
        if (specifier.endsWith('.css')) return {};
        if (specifier === 'leaflet') return { divIcon: (options) => options };
        if (specifier === 'react-leaflet')
            return Object.fromEntries(
                [
                    'MapContainer',
                    'Marker',
                    'Polyline',
                    'Popup',
                    'TileLayer',
                    'Tooltip',
                    'useMap',
                ].map((name) => [name, () => null]),
            );
        if (specifier === 'lucide-react') return icons;
        if (specifier === '@radix-ui/react-avatar') return avatar;
        if (specifier === '@inertiajs/react')
            return {
                usePage: page,
                Head: () => null,
                Link: ({ children, href, as: _as, ...props }) =>
                    React.createElement(
                        'a',
                        {
                            ...props,
                            href: typeof href === 'string' ? href : href.url,
                        },
                        children,
                    ),
            };
        if (specifier.endsWith('.svg')) return { default: '/test-logo.svg' };
        if (specifier.startsWith('@/'))
            return load(resolve(root, specifier.slice(2)));
        if (specifier.startsWith('.'))
            return load(resolve(dirname(filename), specifier));
        return require(specifier);
    }
    const execute = new Script(
        `(function(require, module, exports) { ${compiled}\n})`,
        { filename },
    ).runInThisContext();
    execute(dependency, module, module.exports);
    return module.exports;
}

const { edit: profile } = load(resolve(root, 'routes/profile'));
const { default: Sidebar } = load(
    resolve(root, 'components/application/application-sidebar.tsx'),
);
const { default: Taskbar } = load(
    resolve(root, 'components/application/tablet-taskbar.tsx'),
);

for (const role of ['manager', 'supervisor']) {
    const { [`${role}Navigation`]: navigation } = load(
        resolve(root, `components/application/${role}-navigation.ts`),
    );

    void test(`${role} exposes exactly one My Profile link to the existing self-profile route`, () => {
        const links = navigation
            .flatMap((group) => group.items)
            .filter((item) => item.title === 'My Profile');

        assert.equal(links.length, 1);
        assert.equal(links[0].href, profile.url());
        assert.equal(profile.url(), '/settings/profile');
        assert.ok(links[0].icon);
    });

    for (const [label, Component] of [
        ['desktop sidebar', Sidebar],
        ['tablet taskbar', Taskbar],
    ]) {
        void test(`${role} ${label} renders and highlights My Profile on the existing settings page`, () => {
            currentRole = role;
            const markup = renderToStaticMarkup(
                React.createElement(Component, { navigation }),
            );

            const profileLink = markup
                .match(/<a\b[^>]*>/g)
                .find((link) => link.includes('href="/settings/profile"'));
            assert.match(profileLink, /aria-current="page"/);
            assert.match(markup, /My Profile/);
            assert.doesNotMatch(markup, /settings\/profile\//);
        });
    }

    void test(`${role} retains its operational navigation alongside My Profile`, () => {
        const titles = navigation
            .flatMap((group) => group.items)
            .map((item) => item.title);

        const expected =
            role === 'supervisor'
                ? [
                      'Dashboard',
                      'Weekly Capacity Requests',
                      'Zone Staff',
                      'Weekly Stocks',
                      'Weekly Routes',
                      'Stock Custody',
                  ]
                : [
                      'Dashboard',
                      'Company Staff Account',
                      'Zone Management',
                      'Net Types',
                  ];
        for (const title of expected) assert.ok(titles.includes(title), title);
    });
}

for (const role of ['admin', 'manager']) {
    void test(`${role} dashboard leaves its content area empty`, () => {
        const { default: Dashboard } = load(
            resolve(root, `pages/${role}/dashboard.tsx`),
        );
        assert.equal(renderToStaticMarkup(React.createElement(Dashboard)), '');
    });
}

void test('Supervisor dashboard has only the Plan Next Week navigation action without selecting a week', () => {
    const { default: Dashboard } = load(
        resolve(root, 'pages/supervisor/dashboard.tsx'),
    );
    const { index: weeklyRoutes } = load(
        resolve(root, 'routes/supervisor/route-assignment'),
    );
    const markup = renderToStaticMarkup(React.createElement(Dashboard));
    assert.match(markup, /Plan Next Week/);
    assert.equal((markup.match(/<a\b/g) ?? []).length, 1);
    assert.ok(markup.includes(`href="${weeklyRoutes.url()}"`));
    assert.doesNotMatch(markup, /<form|<button|\?week|Statistics|Production/);
});

void test('Weekly Routes navigation retains the existing route-assignment endpoint', () => {
    const { supervisorNavigation } = load(
        resolve(root, 'components/application/supervisor-navigation.ts'),
    );
    const { index: weeklyRoutes } = load(
        resolve(root, 'routes/supervisor/route-assignment'),
    );
    const links = supervisorNavigation.flatMap((group) => group.items);
    assert.equal(
        links.find((link) => link.title === 'Weekly Routes')?.href,
        weeklyRoutes.url(),
    );
    assert.ok(!links.some((link) => link.title === 'Route Assignment'));
});

void test('the existing Proposed-route edit panel retains its three steps and Cancel performs no save', () => {
    const { default: Planner } = load(
        resolve(root, 'components/application/weekly-route-planner.tsx'),
    );
    let panel;
    let closed = 0;
    function Probe() {
        panel = Planner({
            initial: {
                workers: [],
                drivers: [],
                period: null,
                suggestedName: '',
                canPlan: false,
            },
            company: { latitude: 7.120398, longitude: 80.103569 },
            onClose: () => {
                closed++;
            },
            onComplete: () => {
                throw new Error('Opening or cancelling cannot save a plan');
            },
        });
        return null;
    }
    renderToStaticMarkup(React.createElement(Probe));
    const shell = panel.props.children[0];
    const progress = renderToStaticMarkup(shell.props.header);
    assert.equal((progress.match(/<li\b/g) ?? []).length, 3);
    assert.match(progress, /Assign Quantities/);
    assert.match(progress, /Create Routes &amp; Assign Drivers/);
    assert.match(progress, /Optimize &amp; Review/);
    assert.equal(shell.props.wide, true);
    assert.equal(shell.props.onSubmit, undefined);
    shell.props.footer.props.children[0].props.onClick();
    assert.equal(closed, 1);
});

void test('upcoming route preview shows delivery, collection and combined stops without planning controls', () => {
    const { default: UpcomingRouteStopsPanel } = load(
        resolve(root, 'components/application/upcoming-route-stops-panel.tsx'),
    );
    const panel = UpcomingRouteStopsPanel({
        period: { start: '2027-01-04', end: '2027-01-11' },
        stops: [
            {
                user_id: 'worker-a',
                name: 'Combined Worker',
                employee_code: 'OW000003',
                handing_over: [{ type_name: 'No 7001', quantity: 4 }],
                collecting: [{ type_name: 'Bonding Small', quantity: 2 }],
            },
            {
                user_id: 'worker-b',
                name: 'Delivery Worker',
                employee_code: 'OW000004',
                handing_over: [{ type_name: 'No 7001', quantity: 3 }],
                collecting: [],
            },
            {
                user_id: 'worker-c',
                name: 'Collection Worker',
                employee_code: 'OW000005',
                handing_over: [],
                collecting: [{ type_name: 'Bonding Small', quantity: 1 }],
            },
        ],
        onClose: () => {},
    });
    const markup = renderToStaticMarkup(panel.props.children);

    assert.equal(panel.props.title, 'Plan Upcoming Week Routes');
    assert.match(markup, /Combined Worker/);
    assert.match(markup, /Delivery Worker/);
    assert.match(markup, /Collection Worker/);
    assert.equal((markup.match(/Handover:/g) ?? []).length, 3);
    assert.equal((markup.match(/Collection:/g) ?? []).length, 3);
    assert.equal((markup.match(/None \(0 NETs\)/g) ?? []).length, 2);
    assert.match(markup, /No 7001 \(4 NETs\)/);
    assert.match(markup, /Bonding Small \(2 NETs\)/);
    assert.match(markup, /sm:grid-cols-2/);
    assert.doesNotMatch(markup, /lg:grid-cols-3/);
    assert.doesNotMatch(markup, /bg-green-50|bg-brand-blue-light/);
    assert.doesNotMatch(
        markup,
        /Assign Quantities|NET Type|Quantity|Optimize|Save|<input|<select/,
    );

    const empty = UpcomingRouteStopsPanel({
        period: null,
        stops: [],
        onClose: () => {},
    });
    assert.match(
        renderToStaticMarkup(empty.props.children),
        /No deliveries or collections are required for the upcoming week/,
    );
});

void test('route configuration contains name Driver and registered vehicle only and preserves selection relationships', () => {
    const { RouteConfigurationRow } = load(
        resolve(root, 'components/application/weekly-route-planner.tsx'),
    );
    const draft = {
        key: 'r1',
        route_name: 'Route One',
        name_automatic: true,
        worker_ids: [],
        driver_id: '',
    };
    const drivers = [
        {
            user_id: 'd1',
            name: 'Driver One',
            vehicle_id: 'v1',
            vehicle_number: 'CAR 1234',
        },
        {
            user_id: 'd2',
            name: 'Driver Two',
            vehicle_id: 'v2',
            vehicle_number: 'CAR 2345',
        },
    ];
    let changed;
    let removed = false;
    const row = RouteConfigurationRow({
        draft,
        position: 0,
        drivers,
        usedDrivers: ['d2'],
        removable: true,
        onChange: (value) => {
            changed = value;
        },
        onRemove: () => {
            removed = true;
        },
    });
    const find = (node, id) => {
        if (Array.isArray(node))
            return node.flatMap((entry) => find(entry, id));
        if (!React.isValidElement(node)) return [];
        return [
            ...(node.props.id === id || node.props['aria-label'] === id
                ? [node]
                : []),
            ...find(node.props.children, id),
        ];
    };
    const markup = renderToStaticMarkup(row);
    assert.match(markup, /Route name/);
    assert.match(markup, /Registered vehicle/);
    assert.doesNotMatch(
        markup,
        /Worker stop|Add Stop|Assign Individual NETs|stop_sequence/,
    );
    const selector = find(row, 'config-driver-r1')[0];
    assert.deepEqual(selector.props.options, [
        { value: 'd1', label: 'Driver One' },
    ]);
    selector.props.onChange('d1');
    assert.deepEqual(changed, { driver_id: 'd1', vehicle_id: 'v1' });
    find(row, 'Remove Route 1')[0].props.onClick();
    assert.equal(removed, true);
    const selectedRow = RouteConfigurationRow({
        draft: { ...draft, driver_id: 'd1', vehicle_id: 'v1' },
        position: 0,
        drivers,
        usedDrivers: [],
        removable: true,
        onChange: () => {},
        onRemove: () => {},
    });
    const vehicle = find(selectedRow, 'config-vehicle-r1')[0];
    assert.equal(vehicle.props.value, 'CAR 1234');
    assert.equal(vehicle.props.readOnly, true);
    assert.equal(vehicle.props.onChange, undefined);
});

void test('optimized Worker sequence displays the saved suggestion order without allocation or reorder controls', () => {
    const { RouteWorkerSequence } = load(
        resolve(root, 'components/application/weekly-route-planner.tsx'),
    );
    const ids = ['worker-b', 'worker-a'];
    const list = RouteWorkerSequence({
        ids,
        names: new Map([
            ['worker-a', 'First Worker'],
            ['worker-b', 'Second Worker'],
        ]),
        quantities: { 'worker-a': 20, 'worker-b': 25 },
    });
    const markup = renderToStaticMarkup(list);
    assert.ok(markup.indexOf('Second Worker') < markup.indexOf('First Worker'));
    assert.match(markup, /25 NETs/);
    assert.match(markup, /20 NETs/);
    assert.equal((markup.match(/<li\b/g) ?? []).length, 2);
    assert.doesNotMatch(
        markup,
        /<button|<input|<select|draggable|Add Stop|Move stop|Remove stop/,
    );
    assert.deepEqual(ids, ['worker-b', 'worker-a']);
});

void test('fixed route review map disables navigation and fits warehouse Workers and complete road geometry', () => {
    const { default: RouteMap, fitPointsKey } = load(
        resolve(root, 'components/application/route-assignment-map.tsx'),
    );
    const company = { latitude: 7.12, longitude: 80.1 };
    const workers = [
        {
            user_id: 'w1',
            name: 'Worker One',
            employee_code: 'OW000001',
            latitude: 7.15,
            longitude: 80.05,
        },
    ];
    const road = [
        [80.1, 7.12],
        [80.2, 7.25],
        [80.05, 7.15],
    ];
    let tree;
    function Probe({ fixedView }) {
        tree = RouteMap({
            company,
            workers,
            selected: ['w1'],
            fixedView,
            initialPreview: {
                geometry: { type: 'LineString', coordinates: road },
                distance_km: 12,
                duration_seconds: 900,
            },
        });
        return null;
    }
    renderToStaticMarkup(React.createElement(Probe, { fixedView: true }));
    const map = tree.props.children[0];
    for (const option of [
        'dragging',
        'scrollWheelZoom',
        'doubleClickZoom',
        'touchZoom',
        'boxZoom',
        'keyboard',
        'zoomControl',
    ])
        assert.equal(map.props[option], false);
    const fit = map.props.children[1];
    assert.equal(fit.props.fixedView, true);
    const fitted = JSON.parse(fit.props.pointsKey);
    assert.deepEqual(fitted[0], [7.12, 80.1]);
    assert.ok(fitted.some((point) => point[0] === 7.15 && point[1] === 80.05));
    assert.ok(fitted.some((point) => point[0] === 7.25 && point[1] === 80.2));
    assert.deepEqual(JSON.parse(fitPointsKey(company, workers)), [
        [7.12, 80.1],
        [7.15, 80.05],
    ]);
    renderToStaticMarkup(React.createElement(Probe, { fixedView: false }));
    const interactiveMap = tree.props.children[0];
    assert.equal(interactiveMap.props.dragging, undefined);
    assert.equal(interactiveMap.props.zoomControl, undefined);
});

void test('Worker quantity rows keep identity and inputs visible without individual save ticks', () => {
    const { StockQuantityRow } = load(
        resolve(root, 'components/application/weekly-route-planner.tsx'),
    );
    const worker = {
        user_id: 'worker-a',
        name: 'Example Worker',
        employee_code: 'OW000001',
        nets: [
            {
                net_type_id: 'net-a',
                type_name: 'Example NET',
                weekly_capacity: 30,
                remaining: 20,
            },
        ],
    };
    let changed;
    const props = {
        worker,
        input: { net: 'net-a', quantity: '12' },
        busy: false,
        canPlan: true,
        maxQuantity: 50,
        onChange: (value) => {
            changed = value;
        },
    };
    const find = (node, predicate) => {
        if (Array.isArray(node))
            return node.flatMap((child) => find(child, predicate));
        if (!React.isValidElement(node)) return [];
        return [
            ...(predicate(node) ? [node] : []),
            ...find(node.props.children, predicate),
        ];
    };
    const row = StockQuantityRow(props);
    const markup = renderToStaticMarkup(row);
    assert.match(markup, /Example Worker/);
    assert.match(markup, /OW000001/);
    assert.equal(
        find(row, (node) =>
            String(node.props['aria-label'] ?? '').startsWith('Save quantity'),
        ).length,
        0,
    );
    const quantity = find(
        row,
        (node) => node.props.id === 'stock-quantity-worker-a',
    )[0];
    quantity.props.onChange({ target: { value: '15' } });
    assert.deepEqual(changed, { net: 'net-a', quantity: '15' });
    for (const overrides of [{ busy: true }, { canPlan: false }]) {
        const locked = StockQuantityRow({ ...props, ...overrides });
        assert.equal(
            find(
                locked,
                (node) => node.props.id === 'stock-quantity-worker-a',
            )[0].props.disabled,
            true,
        );
    }
    const stock = {
        stock_id: 'stock-a',
        outside_worker_id: worker.user_id,
        worker_name: worker.name,
        net_type_id: 'net-a',
        type_name: 'Example NET',
        planned_quantity: 10,
        week_start_date: '2026-12-28',
        status: 'planned',
        item_count: 0,
    };
    const editable = StockQuantityRow({
        ...props,
        stock,
        input: { net: 'net-a', quantity: '30' },
    });
    assert.doesNotMatch(
        renderToStaticMarkup(editable),
        /Assign Individual NETs/,
    );
    assert.equal(
        find(editable, (node) => node.props.id === 'stock-quantity-worker-a')[0]
            .props.max,
        30,
    );
    const fixed = StockQuantityRow({
        ...props,
        stock: { ...stock, status: 'nets_assigned', item_count: 10 },
    });
    assert.equal(
        find(fixed, (node) => node.props.id === 'stock-quantity-worker-a')[0]
            .props.disabled,
        true,
    );

    let planningChange;
    const planningRow = StockQuantityRow({
        ...props,
        showCapacityAvailability: true,
        input: { net: '', quantity: '' },
        onChange: (value) => {
            planningChange = value;
        },
    });
    find(
        planningRow,
        (node) => node.props.id === 'stock-net-worker-a',
    )[0].props.onChange('net-a');
    assert.deepEqual(planningChange, { net: 'net-a', quantity: '20' });
    const selectedPlanningRow = StockQuantityRow({
        ...props,
        showCapacityAvailability: true,
        input: planningChange,
        onChange: (value) => {
            planningChange = value;
        },
    });
    const editablePlanningInput = find(
        selectedPlanningRow,
        (node) => node.props.id === 'stock-quantity-worker-a',
    )[0];
    assert.equal(editablePlanningInput.props.disabled, false);
    editablePlanningInput.props.onChange({ target: { value: '15' } });
    assert.deepEqual(planningChange, { net: 'net-a', quantity: '15' });
});

void test('weekly stock empty state explains active assignments and leaves cancelled or unavailable Workers distinct', () => {
    const { weeklyStockEmptyMessage } = load(
        resolve(root, 'lib/weekly-stock-allocation.ts'),
    );
    const worker = (stock_id, capacity_percent = '100.00') => ({
        stock_id,
        capacity_percent,
        nets: [{ net_type_id: 'net-a' }],
    });

    assert.equal(
        weeklyStockEmptyMessage([], [worker('active-stock')]),
        'All eligible Workers have been assigned stocks for the upcoming week.',
    );
    assert.equal(
        weeklyStockEmptyMessage([], [worker(null)]),
        'No Workers are currently eligible for stock planning this week.',
    );
    assert.equal(
        weeklyStockEmptyMessage([], [worker(null, '0.00')]),
        'No Workers are currently eligible for stock planning this week.',
    );
    assert.equal(weeklyStockEmptyMessage(['worker-a'], [worker(null)]), null);
});

void test('approval opens a separate read-only loading panel with final approval disabled until stock readiness is known', () => {
    const { default: ApprovalPanel, approvalStockVersion } = load(
        resolve(root, 'components/application/route-approval-panel.tsx'),
    );
    let panel;
    let closed = 0;
    function Probe() {
        panel = ApprovalPanel({
            assignmentId: 'proposed-route',
            onClose: () => closed++,
            onComplete: () => {
                throw new Error('Opening approval must not approve a route');
            },
        });
        return null;
    }
    renderToStaticMarkup(React.createElement(Probe));
    const shell = panel.props.children[0];
    assert.equal(shell.props.title, 'Approve & Assign NETs');
    assert.equal(shell.props.footer.props.children[1].props.disabled, true);
    shell.props.footer.props.children[0].props.onClick();
    assert.equal(closed, 1);
    assert.deepEqual(
        approvalStockVersion({
            stock_id: 'stock-id',
            outside_worker_id: 'worker-id',
            net_type_id: 'net-id',
            planned_quantity: 25,
            week_start_date: '2026-12-28',
            item_count: 0,
            status: 'planned',
            ready: false,
        }),
        {
            outside_worker_id: 'worker-id',
            net_type_id: 'net-id',
            planned_quantity: 25,
            week_start_date: '2026-12-28',
        },
    );
});

void test('route details render when the show response has stop visits but no directory journey summary', () => {
    const { RoutePreviewProgress } = load(
        resolve(root, 'components/application/journey-progress.tsx'),
    );
    const workers = [
        {
            user_id: 'a',
            name: 'Ada',
            stop_sequence: 1,
            visit_status: 'completed',
        },
        {
            user_id: 'b',
            name: 'Ben',
            stop_sequence: 2,
            visit_status: 'arrived',
        },
        {
            user_id: 'c',
            name: 'Cara',
            stop_sequence: 3,
            visit_status: 'skipped',
        },
        { user_id: 'd', name: 'Dara', stop_sequence: 4, visit_status: null },
    ];
    const markup = renderToStaticMarkup(
        React.createElement(RoutePreviewProgress, {
            preview: { assignment: { status: 'in_progress' }, workers },
        }),
    );
    assert.match(markup, /aria-valuenow="25"/);
    assert.match(markup, /1 \/ 4 stops completed/);
    assert.match(markup, /Stop 2: Ben/);
    const planned = renderToStaticMarkup(
        React.createElement(RoutePreviewProgress, {
            preview: {
                assignment: { status: 'scheduled' },
                workers: workers.map((worker) => ({
                    ...worker,
                    visit_status: null,
                })),
            },
        }),
    );
    assert.match(planned, /aria-valuenow="0"/);
    assert.match(planned, /Scheduled/);
    const empty = renderToStaticMarkup(
        React.createElement(RoutePreviewProgress, {
            preview: { assignment: { status: 'scheduled' }, workers: [] },
        }),
    );
    assert.match(empty, /0 \/ 0 stops completed/);
});

const routeCardFixture = (overrides = {}) => ({
    assign_id: 'assignment-a',
    route_id: 'route-a',
    route_name: 'Veyangoda – 28 Dec 2026 – R01',
    schedule_date: '2026-12-28',
    driver_name: 'Example Driver',
    vehicle_number: 'CAV 5688',
    stop_count: 5,
    needs_handover: false,
    status: 'scheduled',
    route_status: 'proposed',
    optimization_status: 'optimized',
    protected_count: 0,
    stop_names: ['Ada', 'Ben', 'Cara', 'Dara', 'Eli'],
    planned_dist_km: '22.214',
    estimated_duration_min: 38,
    journey_progress: {
        completed: 0,
        total: 5,
        current_number: null,
        current_worker: null,
    },
    ...overrides,
});

void test('weekly route card preserves stored route data, stop order, remaining count and actual journey progress', () => {
    const find = (node, predicate) => {
        if (!React.isValidElement(node)) return [];
        return [
            ...(predicate(node) ? [node] : []),
            ...React.Children.toArray(node.props.children).flatMap((child) =>
                find(child, predicate),
            ),
        ];
    };
    const { default: Card } = load(
        resolve(root, 'components/application/weekly-route-card.tsx'),
    );
    let viewed = 0;
    let edited = 0;
    let selected = false;
    const props = {
        route: routeCardFixture({
            driver_photo_url: '/supervisor/zone-staff/driver/photo?v=example',
        }),
        selected: false,
        onSelect: (value) => (selected = value),
        onView: () => viewed++,
        onEdit: () => edited++,
    };
    const card = Card(props);
    const markup = renderToStaticMarkup(card);
    assert.match(markup, /Veyangoda/);
    assert.match(markup, /Mon, 28 Dec 2026/);
    assert.match(markup, /Example Driver/);
    assert.match(markup, /CAV 5688/);
    assert.match(markup, /22\.21/);
    assert.match(markup, /38/);
    assert.match(markup, /\+1 more stop/);
    assert.ok(markup.indexOf('Ada') < markup.indexOf('Ben'));
    assert.ok(markup.indexOf('Ben') < markup.indexOf('Cara'));
    assert.doesNotMatch(markup, />Eli</);
    assert.match(markup, /aria-valuenow="0"/);
    assert.match(markup, /Scheduled/);
    assert.match(markup, /0 \/ 5 stops completed/);
    const driverPhoto = find(
        card,
        (node) => node.props.alt === 'Example Driver',
    )[0];
    assert.equal(
        driverPhoto.props.src,
        '/supervisor/zone-staff/driver/photo?v=example',
    );
    const editButton = find(
        card,
        (node) => node.props.onClick === props.onEdit,
    )[0];
    const viewButton = find(
        card,
        (node) =>
            node.props.onClick === props.onView &&
            node.props.variant === 'outline',
    )[0];
    assert.equal(editButton.props.variant, undefined);
    assert.match(viewButton.props.className, /w-full/);
    assert.match(renderToStaticMarkup(viewButton), /See more/);
    assert.equal(
        find(card, (node) => node.props.className === 'grid gap-2 grid-cols-2')
            .length,
        1,
    );
    assert.match(markup, /5<\/span> stops.*22\.21<\/span> km.*38<\/span> min/);
    find(card, (node) =>
        node.props['aria-label']?.startsWith('Select '),
    )[0].props.onCheckedChange(true);
    assert.equal(selected, true);
    find(
        card,
        (node) => node.props.onClick === props.onView,
    )[0].props.onClick();
    find(
        card,
        (node) => node.props.onClick === props.onEdit,
    )[0].props.onClick();
    assert.equal(viewed, 1);
    assert.equal(edited, 1);
    const underway = renderToStaticMarkup(
        Card({
            ...props,
            route: routeCardFixture({
                status: 'in_progress',
                route_status: 'approved',
                journey_progress: {
                    completed: 2,
                    total: 5,
                    current_number: 3,
                    current_worker: 'Cara',
                },
            }),
        }),
    );
    assert.match(underway, /aria-valuenow="40"/);
    assert.match(underway, /2 \/ 5 stops completed/);
    assert.doesNotMatch(underway, /Edit Route|Select Veyangoda/);
});

void test('route selection and remaining sequential reviews exclude immutable, protected and invisible routes', () => {
    const { selectedProposedRoutes } = load(
        resolve(root, 'components/application/weekly-route-card.tsx'),
    );
    const routes = [
        routeCardFixture(),
        ...[
            { route_status: 'approved' },
            { route_status: 'cancelled' },
            { status: 'in_progress' },
            { status: 'completed' },
            { status: 'cancelled' },
            { protected_count: 1 },
        ].map((changes, position) =>
            routeCardFixture({ assign_id: `locked-${position}`, ...changes }),
        ),
        routeCardFixture({ assign_id: 'assignment-b' }),
    ];
    const ids = [
        ...routes.map((route) => route.assign_id),
        'not-on-current-page',
    ];
    assert.deepEqual(
        selectedProposedRoutes(routes, ids).map((route) => route.assign_id),
        ['assignment-a', 'assignment-b'],
    );
    const afterSuccess = ids.filter((id) => id !== 'assignment-a');
    assert.deepEqual(
        selectedProposedRoutes(routes, afterSuccess).map(
            (route) => route.assign_id,
        ),
        ['assignment-b'],
    );
    assert.deepEqual(selectedProposedRoutes(routes, []), []);
    const unavailable = renderToStaticMarkup(
        load(
            resolve(root, 'components/application/weekly-route-card.tsx'),
        ).default({
            route: routeCardFixture({
                planned_dist_km: null,
                estimated_duration_min: null,
            }),
            selected: false,
            onSelect() {},
            onEdit() {},
            onView() {},
        }),
    );
    assert.doesNotMatch(unavailable, /22\.21|38/);
});

// Synthetic UI only: every application request is intercepted; no request reaches a submission API.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

const origin = 'http://127.0.0.1:8019';
const cancellationMode = process.env.IOMDMS_UI_CAPACITY_CANCELLATION === 'true';
const bulkMode = process.env.IOMDMS_UI_CAPACITY_BULK === 'true';
const supervisorMode =
    bulkMode || process.env.IOMDMS_UI_CAPACITY_SUPERVISOR === 'true';
const edge = [
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
].find(existsSync);
assert.ok(edge);
const profile = await mkdtemp(path.join(tmpdir(), 'iomdms-capacity-ui-'));
assert.equal(path.dirname(path.resolve(profile)), path.resolve(tmpdir()));
assert.ok(path.basename(profile).startsWith('iomdms-capacity-ui-'));
const delay = (ms = 100) => new Promise((resolve) => setTimeout(resolve, ms));
let browser;
let socket;
try {
    const html = await (await fetch(`${origin}/login`)).text();
    const match = html.match(
        /(<script data-page="app" type="application\/json">)([\s\S]*?)(<\/script>)/,
    );
    assert.ok(match, 'Local login shell required.');
    const shell = JSON.parse(match[2]);
    const page = {
        ...shell,
        component: `${supervisorMode ? 'supervisor' : 'worker'}/weekly-capacity-requests`,
        url: `/${supervisorMode ? 'supervisor' : 'worker'}/weekly-capacity-requests`,
        props: {
            ...shell.props,
            auth: {
                user: {
                    user_id: '20000000-0000-4000-8000-000000000001',
                    name: 'Synthetic Worker',
                    email: 'synthetic@example.invalid',
                    role: supervisorMode ? 'supervisor' : 'outside_worker',
                    account_status: 'active',
                    email_verified_at: '2026-12-30T00:00:00Z',
                    account_verification_required: false,
                },
            },
            errors: {},
            flash: {},
            supervisor: supervisorMode,
            notice: null,
            period: { start: '2027-01-04', end: '2027-01-11' },
            filters: { search: '', status: 'all', week: 'all' },
            counts: { all: 0, pending: 0, approved: 0, rejected: 0 },
            requests: {
                data: [],
                prev_page_url: null,
                next_page_url: null,
                current_page: 1,
                last_page: 1,
                total: 0,
            },
        },
    };
    const history = ['pending', 'approved', 'rejected', 'cancelled'].map(
        (status, index) => ({
            request_id: `70000000-0000-4000-8000-${String(index + 1).padStart(12, '0')}`,
            worker_name: 'Synthetic Worker With A Long Name '.repeat(3),
            employee_code: 'OW999999',
            week_start_date: supervisorMode
                ? ['2027-01-04', '2026-12-28', '2026-12-21', '2026-12-14'][
                      index
                  ]
                : '2027-01-04',
            requested_capacity_percent: '70.00',
            reason:
                index === 3
                    ? 'LongManufacturingReason'.repeat(30)
                    : 'Synthetic mobile request history',
            status,
            requested_at: '2026-12-30T06:30:00Z',
            reviewed_by: ['approved', 'rejected'].includes(status)
                ? '80000000-0000-4000-8000-000000000001'
                : null,
            reviewer_name: ['approved', 'rejected'].includes(status)
                ? 'Synthetic Supervisor'
                : null,
            reviewed_at: ['approved', 'rejected'].includes(status)
                ? '2026-12-30T07:30:00Z'
                : null,
        }),
    );
    if (bulkMode)
        history.push({
            ...history[0],
            request_id: '70000000-0000-4000-8000-000000000005',
            worker_name: 'Second Synthetic Worker',
            employee_code: 'OW999998',
            requested_capacity_percent: '0.00',
        });
    browser = spawn(
        edge,
        [
            '--headless=new',
            '--disable-gpu',
            '--no-first-run',
            '--no-default-browser-check',
            '--remote-debugging-port=0',
            `--user-data-dir=${profile}`,
            'about:blank',
        ],
        { stdio: 'ignore', windowsHide: true },
    );
    let port;
    for (let i = 0; i < 100; i++) {
        try {
            port = (
                await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')
            ).split('\n')[0];
            break;
        } catch {
            await delay();
        }
    }
    assert.ok(port, 'Edge startup failed.');
    const tabs = await (
        await fetch(`http://127.0.0.1:${port}/json/list`)
    ).json();
    socket = new WebSocket(
        tabs.find((tab) => tab.type === 'page').webSocketDebuggerUrl,
    );
    await new Promise((resolve, reject) => {
        socket.onopen = resolve;
        socket.onerror = reject;
    });
    let serial = 0;
    const pending = new Map();
    const errors = [];
    const submissions = [];
    let rejectNext = true;
    const send = (method, params = {}) =>
        new Promise((resolve, reject) => {
            const id = ++serial;
            pending.set(id, { resolve, reject });
            socket.send(JSON.stringify({ id, method, params }));
        });
    const evaluate = async (expression) => {
        const result = await send('Runtime.evaluate', {
            expression,
            returnByValue: true,
            awaitPromise: true,
        });
        if (result.exceptionDetails)
            throw new Error(
                result.exceptionDetails.exception?.description ??
                    result.exceptionDetails.text,
            );
        return result.result.value;
    };
    const wait = async (expression) => {
        for (let i = 0; i < 100; i++) {
            if (await evaluate(expression)) return;
            await delay();
        }
        throw new Error(
            `Timed out: ${expression}; ${JSON.stringify({ errors, body: await evaluate('document.body.innerText.slice(0,500)'), scripts: await evaluate('[...document.scripts].map(s=>s.src)') })}`,
        );
    };
    const fulfill = (id, body, headers = [], code = 200) =>
        send('Fetch.fulfillRequest', {
            requestId: id,
            responseCode: code,
            responseHeaders: headers,
            body: Buffer.from(body).toString('base64'),
        });
    socket.onmessage = async (event) => {
        const message = JSON.parse(event.data);
        if (message.id) {
            const entry = pending.get(message.id);
            pending.delete(message.id);
            if (message.error) entry?.reject(new Error(message.error.message));
            else entry?.resolve(message.result);
            return;
        }
        if (message.method === 'Runtime.exceptionThrown')
            errors.push(
                message.params.exceptionDetails.exception?.description ??
                    message.params.exceptionDetails.text,
            );
        if (
            message.method === 'Log.entryAdded' &&
            message.params.entry.level === 'error'
        )
            errors.push(message.params.entry.text);
        if (message.method !== 'Fetch.requestPaused') return;
        const { requestId, request } = message.params;
        const url = new URL(request.url);
        if (request.method !== 'GET') {
            if (
                bulkMode &&
                request.method === 'POST' &&
                url.pathname.startsWith(`${page.url}/selected/`)
            ) {
                const data = JSON.parse(request.postData);
                submissions.push(data);
                const decision = url.pathname.split('/').at(-1);
                for (const row of page.props.requests.data)
                    if (data.request_ids.includes(row.request_id)) {
                        row.status = decision;
                        row.reviewer_name = 'Synthetic Supervisor';
                        row.reviewed_by =
                            '80000000-0000-4000-8000-000000000001';
                        row.reviewed_at = '2026-12-30T07:30:00Z';
                    }
                page.props.counts = Object.fromEntries(
                    ['all', 'pending', 'approved', 'rejected', 'cancelled'].map(
                        (key) => [
                            key,
                            page.props.requests.data.filter(
                                (row) => key === 'all' || row.status === key,
                            ).length,
                        ],
                    ),
                );
                await delay(300);
                await fulfill(requestId, JSON.stringify(page), [
                    { name: 'Content-Type', value: 'application/json' },
                    { name: 'X-Inertia', value: 'true' },
                ]);
                return;
            }
            if (
                cancellationMode &&
                request.method === 'POST' &&
                url.pathname === `${page.url}/${history[0].request_id}/cancel`
            ) {
                submissions.push(JSON.parse(request.postData));
                page.props.requests.data[0].status = 'cancelled';
                page.props.counts = {
                    all: 4,
                    pending: 0,
                    approved: 1,
                    rejected: 1,
                    cancelled: 2,
                };
                await delay(300);
                await fulfill(requestId, JSON.stringify(page), [
                    { name: 'Content-Type', value: 'application/json' },
                    { name: 'X-Inertia', value: 'true' },
                ]);
                return;
            }
            if (url.pathname === page.url && request.method === 'POST') {
                submissions.push(JSON.parse(request.postData));
                const response = {
                    ...page,
                    props: {
                        ...page.props,
                        errors: rejectNext
                            ? {
                                  request:
                                      'A pending or approved request already exists for this week.',
                              }
                            : {},
                    },
                };
                rejectNext = false;
                await delay(300);
                await fulfill(requestId, JSON.stringify(response), [
                    { name: 'Content-Type', value: 'application/json' },
                    { name: 'X-Inertia', value: 'true' },
                ]);
            } else await fulfill(requestId, '', [], 204);
            return;
        }
        if (url.pathname === page.url) {
            if (
                supervisorMode &&
                Object.entries(request.headers).some(
                    ([key, value]) =>
                        key.toLowerCase() === 'x-inertia' && value === 'true',
                )
            ) {
                const week = url.searchParams.get('week') ?? 'all';
                const status = url.searchParams.get('status') ?? 'all';
                const search = url.searchParams.get('search') ?? '';
                const matching = history.filter(
                    (row) =>
                        (week === 'all' ||
                            (week === 'previous' &&
                                row.week_start_date < '2026-12-28') ||
                            (week === 'current' &&
                                row.week_start_date === '2026-12-28') ||
                            (week === 'upcoming' &&
                                row.week_start_date === '2027-01-04')) &&
                        `${row.worker_name} ${row.employee_code} ${row.reason}`
                            .toLowerCase()
                            .includes(search.toLowerCase()),
                );
                page.props.filters = { week, status, search };
                page.props.counts = Object.fromEntries(
                    ['all', 'pending', 'approved', 'rejected', 'cancelled'].map(
                        (key) => [
                            key,
                            matching.filter(
                                (row) => key === 'all' || row.status === key,
                            ).length,
                        ],
                    ),
                );
                const data = matching.filter(
                    (row) => status === 'all' || row.status === status,
                );
                page.props.requests = {
                    ...page.props.requests,
                    data,
                    total: data.length,
                };
                assert.equal(
                    url.searchParams.has('page'),
                    false,
                    'Changing filters must reset pagination.',
                );
                await fulfill(
                    requestId,
                    JSON.stringify({ ...page, url: url.pathname + url.search }),
                    [
                        { name: 'Content-Type', value: 'application/json' },
                        { name: 'X-Inertia', value: 'true' },
                    ],
                );
                return;
            }
            const body = html
                .replaceAll(
                    '/resources/js/pages/auth/login.tsx',
                    `/resources/js/pages/${page.component}.tsx`,
                )
                .replace(
                    match[0],
                    match[1] +
                        JSON.stringify(page).replaceAll('<', '\\u003c') +
                        match[3],
                );
            await fulfill(requestId, body, [
                { name: 'Content-Type', value: 'text/html' },
            ]);
        } else if (url.pathname === '/session-status') {
            await fulfill(
                requestId,
                JSON.stringify({
                    identity:
                        page.props.auth.user.user_id +
                        ':' +
                        page.props.auth.user.role,
                }),
                [{ name: 'Content-Type', value: 'application/json' }],
            );
        } else if (/\.(?:js|css|png|svg|woff2?)(?:$|\?)/.test(url.pathname)) {
            await send('Fetch.continueRequest', { requestId });
        } else
            await fulfill(requestId, '{}', [
                { name: 'Content-Type', value: 'application/json' },
            ]);
    };
    await send('Browser.grantPermissions', {
        origin,
        permissions: ['localNetworkAccess', 'loopbackNetwork', 'localNetwork'],
    });
    await send('Page.enable');
    await send('Log.enable');
    await send('Runtime.enable');
    await send('Fetch.enable', {
        patterns: [{ urlPattern: `${origin}/*`, requestStage: 'Request' }],
    });
    const dialog = `document.querySelector('[role="dialog"][data-state="open"]')`;
    const button = (text) =>
        `[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===${JSON.stringify(text)})`;
    const press = async (key, code) => {
        await send('Input.dispatchKeyEvent', {
            type: 'keyDown',
            key,
            code: key,
            windowsVirtualKeyCode: code,
        });
        await send('Input.dispatchKeyEvent', {
            type: 'keyUp',
            key,
            code: key,
            windowsVirtualKeyCode: code,
        });
    };
    const click = async (expression, mobile) => {
        await evaluate(
            `(async()=>{const e=${expression};e.scrollIntoView({block:'center',behavior:'instant'});const animations=[];for(let node=e;node;node=node.parentElement)animations.push(...node.getAnimations().filter(a=>a.effect?.getTiming().iterations!==Infinity));await Promise.all(animations.map(a=>a.finished.catch(()=>{})));await new Promise(requestAnimationFrame)})()`,
        );
        const point = await evaluate(
            `(()=>{const e=${expression};e.scrollIntoView({block:'center'});const r=e.getBoundingClientRect();return{x:r.x+r.width/2,y:r.y+r.height/2}})()`,
        );
        if (mobile) {
            await send('Input.dispatchTouchEvent', {
                type: 'touchStart',
                touchPoints: [point],
            });
            await send('Input.dispatchTouchEvent', {
                type: 'touchEnd',
                touchPoints: [],
            });
        } else {
            await send('Input.dispatchMouseEvent', {
                type: 'mousePressed',
                ...point,
                button: 'left',
                clickCount: 1,
            });
            await send('Input.dispatchMouseEvent', {
                type: 'mouseReleased',
                ...point,
                button: 'left',
                clickCount: 1,
            });
        }
    };
    for (const width of supervisorMode
        ? [1280, 768, 360, 390, 430]
        : [1280, 360, 390, 430]) {
        const mobile = width < 768;
        rejectNext = true;
        const start = submissions.length;
        if (cancellationMode || supervisorMode) {
            page.props.filters = { search: '', status: 'all', week: 'all' };
            page.props.requests = {
                ...page.props.requests,
                data: structuredClone(history),
                total: history.length,
            };
            page.props.counts = {
                all: history.length,
                pending: bulkMode ? 2 : 1,
                approved: 1,
                rejected: 1,
                cancelled: 1,
            };
        }
        await send('Emulation.setDeviceMetricsOverride', {
            width,
            height: mobile ? 740 : 900,
            deviceScaleFactor: 1,
            mobile,
        });
        await send('Emulation.setTouchEmulationEnabled', { enabled: mobile });
        await send('Page.navigate', { url: `${origin}${page.url}` });
        if (supervisorMode && mobile) {
            await wait(
                `Boolean(document.body?.textContent.includes('Larger Screen Required'))`,
            );
            console.log(
                `PASS ${width}px: existing Supervisor phone access restriction preserved`,
            );
            continue;
        }
        await wait(
            supervisorMode
                ? `Boolean(document.querySelector('#capacity-request-week'))`
                : `Boolean(${button('Request Capacity Adjustment')})`,
        );
        if (bulkMode) {
            assert.equal(
                await evaluate(
                    `getComputedStyle(document.querySelector('section[aria-label="Weekly capacity requests"]')).gridTemplateColumns.split(' ').length`,
                ),
                width >= 1280 ? 2 : 1,
            );
            assert.equal(
                await evaluate(
                    `document.querySelector('section[aria-label="Weekly capacity requests"] article').textContent.includes('4 Jan 2027 – 10 Jan 2027')`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `document.querySelector('section[aria-label="Weekly capacity requests"] article [role="img"]').getAttribute('aria-label')`,
                ),
                'Available capacity: 70%',
            );
            assert.equal(
                await evaluate(
                    `[...document.querySelectorAll('section[aria-label="Weekly capacity requests"] article [role="img"]')].some(e=>e.getAttribute('aria-label')==='Available capacity: 0%' && e.querySelector('circle[stroke-opacity]').getAttribute('stroke-opacity')==='0')`,
                ),
                true,
            );
            const all = `document.querySelector('[role="checkbox"][aria-label="Select all eligible requests on this page"]')`;
            const row = `document.querySelector('section[aria-label="Weekly capacity requests"] article [role="checkbox"]')`;
            assert.equal(
                await evaluate(
                    `!${button('Approve Selected')} && !${button('Reject Selected')}`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `document.querySelectorAll('section[aria-label="Weekly capacity requests"] article [role="checkbox"]').length`,
                ),
                2,
            );
            assert.equal(
                await evaluate(
                    `document.querySelectorAll('section[aria-label="Weekly capacity requests"] article button:not([role="checkbox"])').length===0`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `['Requested week','Available capacity','Reason'].every(text=>document.querySelector('section[aria-label="Weekly capacity requests"] article').textContent.includes(text))`,
                ),
                true,
            );
            await click(row, mobile);
            await wait(`${all}.getAttribute('data-state')==='indeterminate'`);
            assert.equal(
                await evaluate(
                    `Boolean(${button('Approve Selected')}) && Boolean(${button('Reject Selected')})`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `(()=>{const e=document.createElement('span');e.style.backgroundColor='var(--color-brand-blue)';document.body.append(e);const match=getComputedStyle(e).backgroundColor===getComputedStyle(${button('Approve Selected')}).backgroundColor;e.remove();return match})()`,
                ),
                true,
            );
            await click(all, mobile);
            await wait(`document.body.textContent.includes('2 / 2 selected')`);
            await click(all, mobile);
            await wait(`document.body.textContent.includes('0 / 2 selected')`);
            assert.equal(
                await evaluate(
                    `!${button('Approve Selected')} && !${button('Reject Selected')}`,
                ),
                true,
            );
            await click(all, mobile);
            const action =
                width === 1280 ? 'Approve Selected' : 'Reject Selected';
            const confirm =
                width === 1280 ? 'Confirm Approval' : 'Confirm Rejection';
            await click(button(action), mobile);
            await wait(`Boolean(${dialog}) && Boolean(${button(confirm)})`);
            assert.equal(await evaluate(`${button(confirm)}.disabled`), true);
            assert.equal(
                await evaluate(
                    `${dialog}.textContent.includes('Second Synthetic Worker') && ${dialog}.textContent.includes('Requested week:') && ${dialog}.textContent.includes('Reason:')`,
                ),
                true,
            );
            await click(button('Cancel'), mobile);
            await wait(`!${dialog}`);
            await wait(`!document.querySelector('[data-account-panel]')`);
            assert.equal(submissions.length, start);
            await click(button(action), mobile);
            await wait(`Boolean(${dialog}) && Boolean(${button(confirm)})`);
            await click(`${dialog}.querySelector('[role="checkbox"]')`, mobile);
            await wait(`!${button(confirm)}.disabled`);
            await evaluate(
                `${button(confirm)}.click();${button(confirm)}.click()`,
            );
            await wait(`!${dialog}`);
            await delay(350);
            assert.equal(submissions.length, start + 1);
            assert.deepEqual(submissions[start], {
                confirmed: true,
                request_ids: [history[0].request_id, history[4].request_id],
            });
            assert.equal(await evaluate(`Boolean(${all})`), false);
            assert.equal(
                await evaluate(
                    `document.documentElement.scrollWidth>innerWidth`,
                ),
                false,
            );
            console.log(
                `PASS ${width}px: clear request details, right-aligned actions, eligible-only selection, Select All/indeterminate/clear, reviewed summaries, acknowledgment, exact bulk payload and duplicate-click guard`,
            );
            continue;
        }
        if (supervisorMode) {
            assert.equal(
                await evaluate(
                    `document.querySelector('h1').textContent.trim()`,
                ),
                'Capacity Requests',
            );
            assert.equal(
                await evaluate(
                    `document.body.textContent.includes('Upcoming week:')`,
                ),
                false,
            );
            assert.equal(
                await evaluate(
                    `document.documentElement.scrollWidth>innerWidth`,
                ),
                false,
            );
            assert.equal(
                await evaluate(
                    `document.querySelector('[aria-label="Filter requests by status"]').querySelectorAll('button').length`,
                ),
                5,
            );
            const selectWeek = async (week, total) => {
                await evaluate(
                    `(()=>{const s=document.querySelector('#capacity-request-week');s.value=${JSON.stringify(week)};s.dispatchEvent(new Event('change',{bubbles:true}))})()`,
                );
                await wait(
                    `new URL(location.href).searchParams.get('week')===${JSON.stringify(week)} && document.querySelectorAll('section[aria-label="Weekly capacity requests"] article').length===${total}`,
                );
            };
            await selectWeek('previous', 2);
            await selectWeek('current', 1);
            await selectWeek('upcoming', 1);
            assert.equal(
                await evaluate(
                    `Boolean(document.querySelector('section[aria-label="Weekly capacity requests"] article [role="checkbox"]')) && !${button('Approve')} && !${button('Reject')}`,
                ),
                true,
            );
            await selectWeek('all', 4);
            await selectWeek('previous', 2);
            await click(
                `[...document.querySelector('[aria-label="Filter requests by status"]').querySelectorAll('button')].find(b=>b.textContent.trim().startsWith('Cancelled'))`,
                mobile,
            );
            await wait(
                `new URL(location.href).searchParams.get('status')==='cancelled' && document.querySelectorAll('section[aria-label="Weekly capacity requests"] article').length===1`,
            );
            await evaluate(
                `(()=>{const input=document.querySelector('#capacity-request-search');Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(input,'OW999999');input.dispatchEvent(new Event('input',{bubbles:true}))})()`,
            );
            await evaluate(
                `document.querySelector('#capacity-request-search').form.requestSubmit()`,
            );
            await wait(
                `new URL(location.href).searchParams.get('search')==='OW999999'`,
            );
            assert.equal(
                await evaluate(
                    `new URL(location.href).searchParams.get('week')`,
                ),
                'previous',
            );
            assert.equal(
                await evaluate(
                    `new URL(location.href).searchParams.get('status')`,
                ),
                'cancelled',
            );
            await click(
                `document.querySelector('button[aria-label="Clear search"]')`,
                mobile,
            );
            await wait(
                `new URL(location.href).searchParams.get('search')===''`,
            );
            assert.equal(
                await evaluate(
                    `new URL(location.href).searchParams.get('week')`,
                ),
                'previous',
            );
            assert.equal(
                await evaluate(
                    `document.documentElement.scrollWidth>innerWidth`,
                ),
                false,
            );
            console.log(
                `PASS ${width}px: Supervisor title, responsive week/status panel, all week choices, combined search/status/week, clear search, pagination reset and review actions`,
            );
            continue;
        }
        if (cancellationMode) {
            await evaluate('window.scrollTo(0,0)');
            await delay(250);
            const layout = await evaluate(
                `(()=>{const h=document.querySelector('h1').getBoundingClientRect(),nav=document.querySelector('header').getBoundingClientRect(),b=${button('Request Capacity Adjustment')}.getBoundingClientRect(),cards=[...document.querySelectorAll('section[aria-label="Weekly capacity requests"] article')].map(e=>e.getBoundingClientRect());return{overflow:document.documentElement.scrollWidth>innerWidth,titleClear:h.top>=nav.bottom,titleSize:parseFloat(getComputedStyle(document.querySelector('h1')).fontSize),buttonBelow:b.top>=h.bottom,oneColumn:cards[1].top>=cards[0].bottom,scopedHeader:getComputedStyle(document.querySelector('.application-reveal-header')).position}})()`,
            );
            assert.equal(layout.overflow, false);
            assert.equal(layout.titleClear, true);
            assert.equal(layout.scopedHeader, 'static');
            if (mobile) {
                assert.ok(layout.titleSize <= 20);
                assert.equal(layout.buttonBelow, true);
                assert.equal(layout.oneColumn, true);
            }
            assert.equal(
                await evaluate(
                    `[...document.querySelectorAll('section[aria-label="Weekly capacity requests"] article')[1].querySelectorAll('button')].filter(b=>b.textContent.trim()==='Cancel Request').length`,
                ),
                0,
                'Approved card must be read-only.',
            );
            await click(button('View reason'), mobile);
            await wait(`Boolean(${button('Hide reason')})`);
            assert.equal(
                await evaluate(
                    `${button('Hide reason')}.getAttribute('aria-expanded')`,
                ),
                'true',
            );
            await click(button('Hide reason'), mobile);
            await wait(`!${button('Hide reason')}`);
            assert.ok(
                await evaluate(
                    `document.querySelector('[aria-label="Filter requests by status"]').textContent.replaceAll(' ', '').includes('All4')`,
                ),
            );
            await evaluate(
                `window.scrollTo({top:document.documentElement.scrollHeight,behavior:'instant'})`,
            );
            await delay();
            assert.equal(
                await evaluate(
                    `document.querySelectorAll('section[aria-label="Weekly capacity requests"] article')[3].getBoundingClientRect().bottom<=document.querySelector('nav[aria-label="Worker navigation"]').getBoundingClientRect().top`,
                ),
                true,
                'Bottom navigation obscures the last card.',
            );
            assert.equal(
                await evaluate(
                    `document.documentElement.scrollWidth<=innerWidth`,
                ),
                true,
            );
            await click(button('Cancel Request'), mobile);
            await wait(
                `Boolean(${dialog}) && Boolean(${button('Keep Request')})`,
            );
            await click(button('Keep Request'), mobile);
            await wait(`!${dialog}`);
            await delay(250);
            assert.equal(submissions.length, start);
            await click(button('Cancel Request'), mobile);
            await wait(
                `Boolean(${dialog}) && Boolean(${button('Confirm Cancellation')})`,
            );
            await evaluate(
                `${button('Confirm Cancellation')}.click();${button('Confirm Cancellation')}.click()`,
            );
            await wait(`!${dialog}`);
            await delay(350);
            assert.equal(submissions.length, start + 1);
            assert.deepEqual(submissions[start], { confirmed: true });
            assert.equal(
                await evaluate(`Boolean(${button('Cancel Request')})`),
                false,
            );
            assert.ok(
                await evaluate(
                    `document.querySelector('section[aria-label="Weekly capacity requests"] article').textContent.includes('Cancelled')`,
                ),
            );
            assert.equal(
                await evaluate(
                    `document.querySelector('section[aria-label="Weekly capacity requests"] article').textContent.includes('Supervisor decision')`,
                ),
                false,
            );
            console.log(
                `PASS ${width}px: no header/width/card/footer overlap, status counts, approved read-only, Keep/Confirm cancellation and retained history`,
            );
            continue;
        }
        await click(button('Request Capacity Adjustment'), mobile);
        await wait(
            `Boolean(${dialog}) && Boolean(document.querySelector('#capacity-percent'))`,
        );
        await delay(350);
        assert.equal(
            await evaluate(
                `Boolean(${dialog}.hasAttribute('data-account-panel'))`,
            ),
            !mobile,
        );
        assert.equal(
            await evaluate(`document.querySelector('#capacity-percent').value`),
            '100',
        );
        assert.equal(
            await evaluate(`document.querySelector('#capacity-percent').step`),
            '5',
        );
        assert.equal(
            await evaluate(`document.querySelector('#capacity-percent').min`),
            '5',
        );
        assert.ok(
            await evaluate(
                `${dialog}.textContent.includes('4 Jan 2027 – 10 Jan 2027')`,
            ),
        );
        await click(button('Submit Request'), mobile);
        await delay();
        assert.equal(
            submissions.length,
            start,
            'Required reason must prevent empty submission.',
        );
        await evaluate(`document.querySelector('#capacity-percent').focus()`);
        await press('Home', 36);
        assert.equal(
            await evaluate(`document.querySelector('#capacity-percent').value`),
            '5',
        );
        await press('End', 35);
        for (let i = 0; i < 6; i++) await press('ArrowLeft', 37);
        assert.equal(
            await evaluate(`document.querySelector('#capacity-percent').value`),
            '70',
        );
        await click(`${dialog}.querySelector('[role="checkbox"]')`, mobile);
        assert.equal(
            await evaluate(
                `document.querySelector('#capacity-percent').disabled`,
            ),
            true,
        );
        assert.ok(
            await evaluate(
                `${dialog}.querySelector('output').textContent.includes('0%')`,
            ),
        );
        await click(`${dialog}.querySelector('[role="checkbox"]')`, mobile);
        assert.equal(
            await evaluate(`document.querySelector('#capacity-percent').value`),
            '70',
        );
        assert.equal(
            await evaluate(
                `document.querySelector('#capacity-percent').disabled`,
            ),
            false,
        );
        await evaluate(
            `(()=>{const e=document.querySelector('#capacity-reason');Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype,'value').set.call(e,'Manufacturing capacity for next week');e.dispatchEvent(new Event('input',{bubbles:true}));})()`,
        );
        if (mobile) {
            await send('Emulation.setDeviceMetricsOverride', {
                width,
                height: 480,
                deviceScaleFactor: 1,
                mobile,
            });
            await delay(150);
        }
        const geometry = await evaluate(
            `(()=>{const d=${dialog},r=d.getBoundingClientRect(),h=d.querySelector('[data-slot="dialog-header"], [data-slot="sheet-header"]').getBoundingClientRect(),f=d.querySelector('button[type="submit"]').getBoundingClientRect();return{within:r.left>=0&&r.right<=innerWidth&&r.top>=0&&r.bottom<=innerHeight,header:h.top>=r.top,footer:f.bottom<=r.bottom,center:Math.abs(r.left+r.width/2-innerWidth/2)<2,scrollers:[...d.querySelectorAll('*')].filter(e=>e.tagName!=='TEXTAREA'&&getComputedStyle(e).overflowY==='auto').length,bodyLocked:getComputedStyle(document.body).overflow==='hidden'}})()`,
        );
        assert.equal(geometry.within, true);
        assert.equal(geometry.header, true);
        assert.equal(geometry.footer, true);
        assert.equal(geometry.scrollers, 1);
        assert.equal(geometry.bodyLocked, true);
        if (mobile) assert.equal(geometry.center, true);
        await evaluate(
            `${button('Submit Request')}.click();${button('Submit Request')}.click()`,
        );
        await wait(
            `Boolean(${dialog}) && ${dialog}.textContent.includes('A pending or approved request already exists')`,
        );
        assert.equal(
            submissions.length,
            start + 1,
            'Duplicate clicks must create one intercepted submission.',
        );
        assert.deepEqual(
            {
                week: submissions[start].week_start_date,
                percent: submissions[start].requested_capacity_percent,
                reason: submissions[start].reason,
            },
            {
                week: '2027-01-04',
                percent: '70.00',
                reason: 'Manufacturing capacity for next week',
            },
        );
        await click(`${dialog}.querySelector('[role="checkbox"]')`, mobile);
        await click(button('Submit Request'), mobile);
        await wait(`!${dialog}`);
        assert.equal(submissions.length, start + 2);
        assert.equal(submissions[start + 1].requested_capacity_percent, '0.00');
        assert.equal(
            submissions[start + 1].reason,
            'Manufacturing capacity for next week',
        );
        console.log(
            `PASS ${width}px: layout, scroll/footer, week, slider, unavailable/restore, exact payload, validation and double-submit protection`,
        );
    }
    assert.deepEqual(errors, []);
    console.log(
        'All submissions intercepted; no database writes or real capacity requests.',
    );
    await send('Browser.close');
} finally {
    socket?.close();
    if (browser && browser.exitCode === null) {
        browser.kill();
        await new Promise((resolve) => browser.once('exit', resolve));
    }
    await rm(profile, {
        recursive: true,
        force: true,
        maxRetries: 5,
        retryDelay: 200,
    });
}

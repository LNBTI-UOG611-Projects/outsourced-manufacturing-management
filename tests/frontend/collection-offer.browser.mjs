// Synthetic browser interaction check. All application requests are intercepted;
// collection submissions are captured in memory and never reach Laravel.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

const origin = 'http://127.0.0.1:8019';
const companyReturn = process.env.IOMDMS_UI_COMPANY_RETURN === 'true';
const companyReceipt = process.env.IOMDMS_UI_COMPANY_RECEIPT === 'true';
const openLabel = companyReturn
    ? 'Return Collected Stock to Company'
    : 'Prepare Previous Stock for Collection';
const edge = [
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
].find(existsSync);
assert.ok(
    edge,
    'Microsoft Edge is required for this optional local browser check.',
);
const profile = await mkdtemp(path.join(tmpdir(), 'iomdms-collection-ui-'));
assert.equal(
    path.dirname(path.resolve(profile)),
    path.resolve(tmpdir()),
    'Disposable browser profile must stay inside the system temporary directory.',
);
assert.ok(path.basename(profile).startsWith('iomdms-collection-ui-'));
let browser;
let ws;
try {
    const html = await (await fetch(`${origin}/login`)).text();
    const match = html.match(
        /(<script data-page="app" type="application\/json">)([\s\S]*?)(<\/script>)/,
    );
    assert.ok(
        match,
        'The existing Laravel/Vite login shell must be available.',
    );
    const shell = JSON.parse(match[2]);
    const items = Array.from({ length: 80 }, (_, index) => ({
        item_id: `10000000-0000-4000-8000-${String(index + 1).padStart(12, '0')}`,
        unique_net_no: `NET-${String(index + 51).padStart(6, '0')}`,
        status: 'completed',
    }));
    const user = {
        user_id: '20000000-0000-4000-8000-000000000001',
        name: 'Synthetic Worker',
        role: 'outside_worker',
        email: 'synthetic@example.invalid',
        account_status: 'active',
        email_verified_at: '2026-12-26T08:00:00+05:30',
        account_verification_required: false,
    };
    const card = {
        stock_id: '30000000-0000-4000-8000-000000000001',
        type_name: 'Fishing Net',
        delivery_week: '2026-12-28',
        schedule_date: '2026-12-28',
        planned_quantity: 80,
        offered: 80,
        received: 80,
        withWorker: 80,
        awaitingWorker: 0,
        notReceived: 0,
        needsReview: 0,
        withDriver: 0,
        atCompany: 0,
        collected: 0,
        pendingDriver: 0,
        isPreviousWeek: true,
        pendingOffers: [],
        receiptHistory: [],
        manufacturing: {
            not_started: 0,
            in_progress: 0,
            completed: 80,
            verified: 0,
            partially_completed: 0,
            not_manufactured: 0,
            cancelled: 0,
            problem_reported: 0,
        },
        openDiscrepancies: [],
        collectionHistory: [],
        collectionAvailable: true,
        collection: {
            assignment_id: '40000000-0000-4000-8000-000000000001',
            stock_id: '30000000-0000-4000-8000-000000000001',
            eligible: items,
            ready: false,
        },
    };
    const page = {
        ...shell,
        component: 'worker/stock-custody',
        url: '/worker/stock-custody',
        props: {
            ...shell.props,
            auth: { user },
            flash: {},
            pendingStockReceipts: [],
            filters: { week: 'previous', week_start: '2026-12-28' },
            periods: {
                current: { start: '2027-01-04', end: '2027-01-11' },
                upcoming: { start: '2027-01-11', end: '2027-01-18' },
            },
            previousWeeks: [{ start: '2026-12-28', end: '2027-01-04' }],
            stocks: {
                data: [card],
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            },
        },
    };
    if (companyReturn) {
        user.role = 'delivery_staff';
        page.component = 'driver/stock-route';
        page.url = '/driver/stock-route';
        Object.assign(page.props, {
            filters: {
                week: 'all',
                week_start: '',
                assignment: card.collection.assignment_id,
                direction: 'receive',
                search: '',
                stock: '',
            },
            routes: [
                {
                    assign_id: card.collection.assignment_id,
                    route_name: 'Synthetic approved route',
                    schedule_date: '2027-01-04',
                    vehicle_number: 'SYN-001',
                    delivery_day: 1,
                },
            ],
            periods: { 1: page.props.periods },
            previousWeeks: [],
            today: '2027-01-04',
            workerOptions: [],
            collectionStocks: [],
            routeReady: false,
            stocks: {
                data: [],
                current_page: 1,
                last_page: 1,
                prev_page_url: null,
                next_page_url: null,
            },
            returnArrivalAllowed: true,
            simulationAllowed: false,
            companyReturn: {
                available: true,
                arrived: true,
                settled: false,
                totals: {
                    collected: 80,
                    with_driver: 80,
                    offered: 0,
                    pending: 0,
                    received: 0,
                    not_received: 0,
                },
                all_stops_completed: true,
                stocks: [
                    {
                        ...card.collection,
                        worker_name: 'Synthetic Worker',
                        type_name: 'Fishing Net',
                        week_start: '2026-12-28',
                        status: 'Not Yet Offered',
                        counts: {
                            with_driver: 80,
                            pending: 0,
                            received: 0,
                            not_received: 0,
                        },
                        history: [],
                    },
                ],
            },
        });
    }
    const returnReceipt = {
        handover_id: '50000000-0000-4000-8000-000000000001',
        stock_id: card.stock_id,
        type: 'driver_to_company',
        route_name: 'Synthetic January route',
        worker_name: 'Synthetic Worker',
        sender_name: 'Synthetic Driver',
        type_name: 'Fishing Net',
        stock_week: '2026-12-28',
        schedule_date: '2027-01-04',
        offered_at: '2026-12-26T08:00:00+05:30',
        offered_count: 80,
    };
    if (companyReceipt) {
        user.role = 'supervisor';
        page.component = 'supervisor/stock-custody';
        page.url = '/supervisor/stock-custody';
        Object.assign(page.props, {
            zone: { zone_name: 'Veyangoda' },
            weeks: { ...page.props.periods, previous: [] },
            viewingPeriod: null,
            filters: {
                week: 'all',
                week_start: '',
                mode: 'receive',
                assignment: '',
                search: '',
            },
            routes: [],
            selectedRoute: null,
            stocks: null,
            collectionStocks: [],
            companyReturn: null,
            pendingCompanyReturns: [returnReceipt],
        });
    }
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
    const { readFile } = await import('node:fs/promises');
    const delay = () => new Promise((resolve) => setTimeout(resolve, 100));
    let debugPort;
    for (let n = 0; n < 100; n++) {
        try {
            debugPort = (
                await readFile(path.join(profile, 'DevToolsActivePort'), 'utf8')
            ).split('\n')[0];
            break;
        } catch {
            await delay();
        }
    }
    assert.ok(debugPort, 'Headless Edge did not start.');
    const tabs = await (
        await fetch(`http://127.0.0.1:${debugPort}/json/list`)
    ).json();
    ws = new WebSocket(
        tabs.find((tab) => tab.type === 'page').webSocketDebuggerUrl,
    );
    await new Promise((resolve, reject) => {
        ws.onopen = resolve;
        ws.onerror = reject;
    });
    let sequence = 0;
    const pending = new Map();
    const errors = [];
    let captured;
    const send = (method, params = {}) =>
        new Promise((resolve, reject) => {
            const id = ++sequence;
            pending.set(id, { resolve, reject });
            ws.send(JSON.stringify({ id, method, params }));
        });
    const evaluate = async (expression) => {
        const result = await send('Runtime.evaluate', {
            expression,
            awaitPromise: true,
            returnByValue: true,
        });
        if (result.exceptionDetails)
            throw new Error(
                result.exceptionDetails.exception?.description ??
                    result.exceptionDetails.text,
            );
        return result.result.value;
    };
    const wait = async (expression) => {
        for (let n = 0; n < 100; n++) {
            if (await evaluate(expression)) return;
            await delay();
        }
        throw new Error(
            `Timed out: ${expression}; ${JSON.stringify({ errors, page: await evaluate('document.body.innerText.slice(0,400)') })}`,
        );
    };
    const fulfill = (id, body, headers = []) =>
        send('Fetch.fulfillRequest', {
            requestId: id,
            responseCode: 200,
            responseHeaders: headers,
            body: Buffer.from(body).toString('base64'),
        });
    ws.onmessage = async (event) => {
        const message = JSON.parse(event.data);
        if (message.id) {
            const entry = pending.get(message.id);
            if (entry) {
                pending.delete(message.id);
                if (message.error)
                    entry.reject(new Error(message.error.message));
                else entry.resolve(message.result);
            }
            return;
        }
        if (message.method === 'Runtime.exceptionThrown')
            errors.push(
                message.params.exceptionDetails.exception?.description ??
                    message.params.exceptionDetails.text,
            );
        if (message.method !== 'Fetch.requestPaused') return;
        const { request, requestId } = message.params;
        const url = new URL(request.url);
        if (request.method !== 'GET') {
            if (
                url.pathname.endsWith('/collection') ||
                url.pathname.includes('/company-return/') ||
                url.pathname.endsWith('/confirm')
            ) {
                captured = JSON.parse(request.postData);
                await fulfill(requestId, JSON.stringify(page), [
                    { name: 'Content-Type', value: 'application/json' },
                    { name: 'X-Inertia', value: 'true' },
                ]);
            } else
                await send('Fetch.fulfillRequest', {
                    requestId,
                    responseCode: 204,
                    body: '',
                });
            return;
        }
        if (url.pathname === page.url) {
            const body = html
                .replaceAll(
                    '/resources/js/pages/auth/login.tsx',
                    '/resources/js/pages/' + page.component + '.tsx',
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
        } else if (url.pathname === '/session-status')
            await fulfill(
                requestId,
                JSON.stringify({ identity: user.user_id + ':' + user.role }),
                [{ name: 'Content-Type', value: 'application/json' }],
            );
        else if (
            url.pathname ===
            '/stock-receipts/' + returnReceipt.handover_id
        )
            await fulfill(
                requestId,
                JSON.stringify({
                    handover_id: returnReceipt.handover_id,
                    status: 'pending',
                    offered_at: returnReceipt.offered_at,
                    items,
                }),
                [{ name: 'Content-Type', value: 'application/json' }],
            );
        else if (url.pathname === '/stock-receipts')
            await fulfill(requestId, '{"offers":[]}', [
                { name: 'Content-Type', value: 'application/json' },
            ]);
        else if (url.origin === origin && !url.pathname.startsWith('/build/'))
            await send('Fetch.fulfillRequest', {
                requestId,
                responseCode: 204,
                body: '',
            });
        else await send('Fetch.continueRequest', { requestId });
    };
    await send('Browser.grantPermissions', {
        origin,
        permissions: ['localNetworkAccess', 'loopbackNetwork', 'localNetwork'],
    });
    await send('Page.enable');
    await send('Runtime.enable');
    await send('Fetch.enable', {
        patterns: [{ urlPattern: `${origin}/*`, requestStage: 'Request' }],
    });
    const click = async (expression, touch = false) => {
        const point = await evaluate(
            `(()=>{const e=${expression};e.scrollIntoView({block:'center'});const r=e.getBoundingClientRect();return{x:r.x+r.width-20,y:r.y+r.height/2}})()`,
        );
        if (touch) {
            await send('Input.dispatchTouchEvent', {
                type: 'touchStart',
                touchPoints: [{ x: point.x, y: point.y }],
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
    const button = (text) =>
        `[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===${JSON.stringify(text)})`;
    const firstRow = `document.querySelector('[aria-label="NETs available for collection"] label')`;
    for (const mobile of [false, true]) {
        await send('Emulation.setDeviceMetricsOverride', {
            width: mobile ? (companyReceipt ? 834 : 390) : 1280,
            height: mobile ? (companyReceipt ? 1112 : 844) : 900,
            deviceScaleFactor: 1,
            mobile,
        });
        await send('Emulation.setTouchEmulationEnabled', { enabled: mobile });
        await send('Page.navigate', { url: origin + page.url });
        if (companyReceipt) {
            await wait(`!!(${button('Verify Return')})`);
            await click(button('Verify Return'), mobile);
            const receiptRow = `[...document.querySelectorAll('[role=dialog] label')].find(e=>e.textContent.trim()==='NET-000051')`;
            await wait(`!!(${receiptRow})`);
            assert.equal(
                await evaluate(
                    `[...document.querySelector('[role=dialog]').querySelectorAll('*')].filter(e=>getComputedStyle(e).overflowY==='auto'&&e.scrollHeight>e.clientHeight).length`,
                ),
                1,
            );
            await click(button('Select All'), mobile);
            await wait(
                `document.querySelector('[role=dialog]').textContent.includes('Received 80 / 80')`,
            );
            await click(receiptRow, mobile);
            await wait(
                `document.querySelector('[role=dialog]').textContent.includes('Received 79 / 80')`,
            );
            assert.ok(
                await evaluate(`${receiptRow}.classList.contains('bg-white')`),
            );
            await evaluate(
                `document.querySelector('#receipt-confirmed').click()`,
            );
            await click(button('Confirm Partial Receipt'), mobile);
            await wait(`!!document.querySelector('#not-received-confirmed')`);
            assert.equal(
                await evaluate(`${button('Confirm Partial Receipt')}.disabled`),
                true,
            );
            assert.ok(
                await evaluate(
                    `document.querySelector('[role=dialog]').textContent.includes('NET-000051') && document.querySelector('[role=dialog]').textContent.includes('remain with the Driver')`,
                ),
            );
            await evaluate(
                `(()=>{const e=document.querySelector('#missing-net-explanation');Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype,'value').set.call(e,'The listed synthetic NET was not physically received at Company.');e.dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('#not-received-confirmed').click()})()`,
            );
            await wait(`!${button('Confirm Partial Receipt')}.disabled`);
            const scrollCount = await evaluate(
                `[...document.querySelector('[role=dialog]').querySelectorAll('*')].filter(e=>getComputedStyle(e).overflowY==='auto'&&e.scrollHeight>e.clientHeight).length`,
            );
            assert.ok(
                scrollCount <= 1,
                'Short partial review may fit without scrolling, but must never create nested scrollbars.',
            );
            await click(button('Confirm Partial Receipt'), mobile);
            for (let n = 0; n < 100 && !captured; n++) await delay();
            assert.deepEqual(
                captured.received_ids,
                items.slice(1).map((item) => item.item_id),
            );
            assert.equal(captured.not_received_confirmed, true);
            captured = undefined;
            console.log(
                `PASS ${mobile ? 'tablet touch' : 'desktop mouse'} Supervisor receipt: exact partial IDs, acknowledgment, shortage explanation and one scroll region; write intercepted`,
            );
            continue;
        }
        await wait(`!!(${button(openLabel)})`);
        await click(button(openLabel), mobile);
        await wait(
            `document.querySelectorAll('[aria-label="NETs available for collection"] label').length===80`,
        );
        await click(firstRow, mobile);
        await wait(
            `document.querySelector('[role=dialog] [role=status]').textContent.includes('1 / 80')`,
        );
        assert.ok(
            await evaluate(
                `${firstRow}.classList.contains('bg-green-50') && ${firstRow}.classList.contains('border-green-300') && !!${firstRow}.querySelector('[data-slot="checkbox-indicator"] svg')`,
            ),
        );
        if (!mobile) {
            await evaluate(
                `${firstRow}.querySelector('[role=checkbox]').focus()`,
            );
            await send('Input.dispatchKeyEvent', {
                type: 'keyDown',
                key: ' ',
                code: 'Space',
                windowsVirtualKeyCode: 32,
            });
            await send('Input.dispatchKeyEvent', {
                type: 'keyUp',
                key: ' ',
                code: 'Space',
                windowsVirtualKeyCode: 32,
            });
            await wait(
                `document.querySelector('[role=dialog] [role=status]').textContent.includes('0 / 80')`,
            );
            assert.ok(
                await evaluate(`${firstRow}.classList.contains('bg-white')`),
            );
        }
        await evaluate(
            `document.querySelector('[role=dialog] label[for$="-all"]').click()`,
        );
        await wait(
            `document.querySelector('[role=dialog] [role=status]').textContent.includes('80 / 80')`,
        );
        assert.ok(
            await evaluate(
                `document.querySelector('[role=dialog]').textContent.includes('Deselect All')`,
            ),
        );
        await evaluate(
            `document.querySelector('[role=dialog] label[for$="-all"]').click()`,
        );
        await wait(
            `document.querySelector('[role=dialog] [role=status]').textContent.includes('0 / 80')`,
        );
        const layout = await evaluate(
            `(()=>{const d=document.querySelector('[role=dialog]');const s=[...d.querySelectorAll('*')].filter(e=>getComputedStyle(e).overflowY==='auto'&&e.scrollHeight>e.clientHeight);return{scrolls:s.length,footer:d.lastElementChild.getBoundingClientRect().bottom,top:d.getBoundingClientRect().top,width:d.getBoundingClientRect().width,viewport:innerWidth,height:innerHeight}})()`,
        );
        assert.equal(layout.scrolls, 1);
        assert.ok(
            layout.footer <= layout.height &&
                layout.top >= 0 &&
                layout.width <= layout.viewport,
        );
        await click(firstRow, mobile);
        await click(button('Review Offer'), mobile);
        await wait(
            `!!document.querySelector('[aria-label="NETs to offer for collection"]')`,
        );
        assert.deepEqual(
            await evaluate(
                `[...document.querySelectorAll('[aria-label="NETs to offer for collection"] li')].map(e=>e.textContent)`,
            ),
            ['NET-000051'],
        );
        assert.equal(captured, undefined, 'Review must never submit an offer.');
        await click(
            button(companyReturn ? 'Confirm Return Offer' : 'Confirm Offer'),
            mobile,
        );
        for (let n = 0; n < 100 && !captured; n++) await delay();
        assert.deepEqual(captured.item_ids, [items[0].item_id]);
        assert.equal(captured.confirmed, true);
        captured = undefined;
        console.log(
            `PASS ${mobile ? 'mobile touch' : 'desktop mouse/keyboard'}: selection, green tick, select/deselect all, one scroll region, review and exact-ID intercepted submission`,
        );
    }
    assert.deepEqual(errors, []);
    console.log(
        'All application writes intercepted. No credentials, database records or custody changed.',
    );
    await send('Browser.close');
} finally {
    ws?.close();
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

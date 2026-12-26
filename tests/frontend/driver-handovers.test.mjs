import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';
const source = await readFile(
    new URL('../../resources/js/lib/driver-handovers.ts', import.meta.url),
    'utf8',
);
const compiled = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.ESNext },
}).outputText;
const {
    driverHandoverStatus,
    deliveryDate,
    deliveryWeekRange,
    inclusiveDeliveryWeek,
    workerDeliveryProgress,
    receiptConfirmationTime,
} = await import(
    `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
);
const base = {
    total: 10,
    received: 0,
    missing: 10,
    delivered: 0,
    awaitingWorker: 0,
    pendingOffers: [],
};

await test('delivery weeks display an inclusive Sunday across the year transition without mutating filters', () => {
    const current = { start: '2026-12-28', end: '2027-01-04' };
    const upcoming = { start: '2027-01-04', end: '2027-01-11' };
    assert.deepEqual(inclusiveDeliveryWeek(current), {
        start: '2026-12-28',
        end: '2027-01-03',
    });
    assert.deepEqual(inclusiveDeliveryWeek(upcoming), {
        start: '2027-01-04',
        end: '2027-01-10',
    });
    assert.equal(current.end, '2027-01-04');
    assert.equal(upcoming.end, '2027-01-11');
    assert.equal(deliveryWeekRange(current), '28 Dec 2026 - 3 Jan 2027');
    assert.equal(deliveryWeekRange(upcoming), '4 Jan 2027 - 10 Jan 2027');
});
await test('sender offer is pending, not verified receipt', () =>
    assert.equal(
        driverHandoverStatus({ ...base, pendingOffers: [{}] }, 'receive'),
        'Pending Verification',
    ));
await test('partial receipt preserves missing NETs', () =>
    assert.equal(
        driverHandoverStatus({ ...base, received: 6, missing: 4 }, 'receive'),
        'Partially Received',
    ));
await test('full verified receipt is received', () =>
    assert.equal(
        driverHandoverStatus({ ...base, received: 10, missing: 0 }, 'receive'),
        'Received',
    ));
await test('Driver offer cannot mark NETs delivered before Worker confirmation', () =>
    assert.equal(
        driverHandoverStatus(
            { ...base, received: 10, missing: 0, awaitingWorker: 10 },
            'deliver',
        ),
        'Pending Verification',
    ));
await test('confirmed Worker custody can display delivered', () =>
    assert.equal(
        driverHandoverStatus(
            { ...base, received: 10, missing: 0, delivered: 10 },
            'receive',
        ),
        'Delivered',
    ));
await test('failed receipt is not falsely shown as pending verification', () =>
    assert.equal(driverHandoverStatus(base, 'receive'), 'Not Received'));
await test('delivery dates are stable in Sri Lankan business time', () =>
    assert.equal(deliveryDate('2026-12-23'), '23 Dec 2026'));

await test('delivery week labels show inclusive dates across year boundaries', () => {
    assert.equal(
        deliveryWeekRange({ start: '2026-12-28', end: '2027-01-04' }),
        '28 Dec 2026 - 3 Jan 2027',
    );
    assert.equal(
        deliveryWeekRange({ start: '2026-12-21', end: '2026-12-28' }),
        '21 Dec 2026 - 27 Dec 2026',
    );
});

const delivery = {
    ...base,
    total: 25,
    received: 25,
    missing: 0,
    withDriver: 25,
    awaitingWorker: 0,
    delivered: 0,
    companyNotReceived: 0,
    workerNotReceived: 0,
    needsReview: 0,
    stopDeliveryReady: false,
};
await test('Company verified never means delivered to Worker', () => {
    const result = workerDeliveryProgress(delivery);
    assert.equal(result.current, 'With Driver');
    assert.equal(result.next, 'Deliver to Worker');
    assert.equal(result.complete, false);
});
await test('Company offer and Worker offer have distinct pending stages and no custody transfer', () => {
    assert.equal(
        workerDeliveryProgress({
            ...delivery,
            pendingOffers: [{}],
            received: 0,
            withDriver: 0,
        }).current,
        'Awaiting Company Receipt',
    );
    assert.equal(
        workerDeliveryProgress({ ...delivery, awaitingWorker: 25 }).current,
        'Pending Worker Verification',
    );
    assert.equal(
        workerDeliveryProgress({ ...delivery, awaitingWorker: 25 }).next,
        'Await Worker Verification',
    );
});
await test('24 deliverable NETs accepted completes responsibility despite one Company shortage', () => {
    const result = workerDeliveryProgress({
        ...delivery,
        received: 24,
        companyNotReceived: 1,
        delivered: 24,
        withDriver: 0,
        stopDeliveryReady: true,
    });
    assert.equal(result.current, 'Delivered to Worker');
    assert.equal(result.next, 'Complete Stop');
    assert.equal(result.complete, true);
});
await test('partial Worker confirmation leaves responsibility with Driver', () => {
    const result = workerDeliveryProgress({
        ...delivery,
        delivered: 24,
        withDriver: 1,
        workerNotReceived: 1,
    });
    assert.equal(result.current, 'Partial Worker Receipt');
    assert.equal(result.next, 'Resolve Remaining NETs');
    assert.equal(result.complete, false);
});
await test('a full receipt of only some offered stock still leaves more to deliver', () => {
    const result = workerDeliveryProgress({
        ...delivery,
        delivered: 5,
        withDriver: 20,
    });
    assert.equal(result.current, 'With Driver');
    assert.equal(result.next, 'Deliver to Worker');
});
await test('unaccounted NETs and reviewed custody cannot falsely indicate completion', () => {
    assert.equal(
        workerDeliveryProgress({
            ...delivery,
            received: 24,
            delivered: 24,
            withDriver: 0,
        }).complete,
        false,
    );
    assert.equal(
        workerDeliveryProgress({
            ...delivery,
            delivered: 25,
            withDriver: 0,
            needsReview: 1,
        }).complete,
        false,
    );
    assert.equal(
        workerDeliveryProgress({
            ...delivery,
            delivered: 25,
            withDriver: 0,
            stopDeliveryReady: false,
        }).next,
        'Complete Delivery',
    );
});
await test('no NETs received from Company creates no Worker responsibility', () => {
    const result = workerDeliveryProgress({
        ...delivery,
        received: 0,
        withDriver: 0,
        companyNotReceived: 25,
    });
    assert.equal(result.current, 'No NETs to Deliver');
    assert.equal(result.complete, true);
});
await test('Company receipt time uses its actual confirmation instant in Sri Lanka', () => {
    assert.match(
        receiptConfirmationTime('2026-12-23T17:14:28Z'),
        /23 Dec 2026.*22:44:28.*Asia\/Colombo/,
    );
});

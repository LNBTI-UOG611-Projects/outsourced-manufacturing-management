import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import ts from 'typescript';

async function load(name) {
    const source = await readFile(
        new URL(`../../resources/js/lib/${name}.ts`, import.meta.url),
        'utf8',
    );
    const compiled = ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.ESNext },
    }).outputText;
    return import(
        `data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`
    );
}
const { rememberWorkerHandover, takeWorkerHandover, clearWorkerHandover } =
    await load('worker-handover-intent');
const intent = {
    driver: 'driver',
    assignment: 'route',
    stop: 'arrived-stop',
    stock: 'kusum-stock',
};
function storage() {
    const data = new Map();
    return {
        getItem: (k) => data.get(k) ?? null,
        setItem: (k, v) => data.set(k, v),
        removeItem: (k) => data.delete(k),
    };
}
test('handover intent binds exact Driver route stock and stop and opens once', () => {
    const s = storage();
    rememberWorkerHandover(s, intent, 1000);
    assert.equal(
        takeWorkerHandover(s, 'driver', 'route', 'kusum-stock', 2000).stop,
        'arrived-stop',
    );
    assert.equal(
        takeWorkerHandover(s, 'driver', 'route', 'kusum-stock', 2000),
        null,
    );
});
test('wrong Driver route or stock consumes intent without opening another Worker', () => {
    for (const args of [
        ['other-driver', 'route', 'kusum-stock'],
        ['driver', 'other-route', 'kusum-stock'],
        ['driver', 'route', 'another-stock'],
    ]) {
        const s = storage();
        rememberWorkerHandover(s, intent, 1000);
        assert.equal(takeWorkerHandover(s, ...args, 2000), null);
        assert.equal(
            takeWorkerHandover(s, 'driver', 'route', 'kusum-stock', 2000),
            null,
        );
    }
});
test('expired future malformed and unavailable storage fail gracefully', () => {
    for (const time of [999, 61001]) {
        const s = storage();
        rememberWorkerHandover(s, intent, 1000);
        assert.equal(
            takeWorkerHandover(s, 'driver', 'route', 'kusum-stock', time),
            null,
        );
    }
    const unavailable = {
        setItem() {
            throw Error();
        },
        getItem() {
            throw Error();
        },
        removeItem() {
            throw Error();
        },
    };
    assert.doesNotThrow(() => rememberWorkerHandover(unavailable, intent));
    assert.equal(
        takeWorkerHandover(unavailable, 'driver', 'route', 'kusum-stock'),
        null,
    );
    const s = storage();
    s.setItem('iomdms:worker-handover-intent', 'invalid-json');
    assert.equal(takeWorkerHandover(s, 'driver', 'route', 'kusum-stock'), null);
});
const { journeyDirections } = await load('journey-directions');
test('concurrent direction reads share one request and preserve supplied road geometry', async () => {
    const original = globalThis.fetch;
    let count = 0,
        release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    globalThis.fetch = async (url, options) => {
        count++;
        assert.equal(url, '/driver/routes/approved/directions');
        assert.equal(options.credentials, 'same-origin');
        await gate;
        return {
            ok: true,
            json: async () => ({
                geometry: {
                    coordinates: [
                        [80.1, 7.1],
                        [80.11, 7.12],
                        [80.12, 7.13],
                    ],
                },
            }),
        };
    };
    try {
        const a = journeyDirections('approved'),
            b = journeyDirections('approved');
        assert.equal(a, b);
        release();
        assert.deepEqual(await a, [
            [80.1, 7.1],
            [80.11, 7.12],
            [80.12, 7.13],
        ]);
        assert.equal(count, 1);
    } finally {
        globalThis.fetch = original;
    }
});
test('ORS failure invents no road and never automatically retries', async () => {
    const original = globalThis.fetch;
    let count = 0;
    globalThis.fetch = async () => {
        count++;
        return {
            ok: false,
            json: async () => ({
                message:
                    'Road preview rate limit reached. Please wait before retrying.',
            }),
        };
    };
    try {
        await assert.rejects(journeyDirections('quota'), /rate limit/);
        await Promise.resolve();
        assert.equal(count, 1);
        await assert.rejects(journeyDirections('quota'), /rate limit/);
        assert.equal(count, 2);
    } finally {
        globalThis.fetch = original;
    }
});
test('network and non-JSON errors return safe useful messages', async () => {
    const original = globalThis.fetch;
    try {
        globalThis.fetch = async () => {
            throw Error('sensitive network details');
        };
        await assert.rejects(
            journeyDirections('offline'),
            /^Error: Road directions could not load/,
        );
        globalThis.fetch = async () => ({
            json: async () => {
                throw Error('raw HTML');
            },
        });
        await assert.rejects(
            journeyDirections('bad-response'),
            /^Error: Road directions are unavailable/,
        );
    } finally {
        globalThis.fetch = original;
    }
});

test('failed or cancelled arrival clears its one-time Worker handover intent', () => {
    const s = storage();
    rememberWorkerHandover(s, intent, 1000);
    clearWorkerHandover(s);
    assert.equal(
        takeWorkerHandover(s, 'driver', 'route', 'kusum-stock', 2000),
        null,
    );
});
test('changing destination requests a new leg rather than sharing stale route directions', async () => {
    const original = globalThis.fetch,
        calls = [];
    globalThis.fetch = async (url) => {
        calls.push(url);
        return {
            ok: true,
            json: async () => ({
                geometry: {
                    coordinates: [
                        [80.1, 7.1],
                        [80.2, 7.2],
                    ],
                },
            }),
        };
    };
    try {
        await journeyDirections('route', 'kusum');
        await journeyDirections('route', 'onethra');
        assert.deepEqual(calls, [
            '/driver/routes/route/directions?destination=kusum',
            '/driver/routes/route/directions?destination=onethra',
        ]);
    } finally {
        globalThis.fetch = original;
    }
});

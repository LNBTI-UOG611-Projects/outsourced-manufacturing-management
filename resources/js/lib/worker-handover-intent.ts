const key = 'iomdms:worker-handover-intent';
type Intent = {
    driver: string;
    assignment: string;
    stop: string;
    stock: string;
    created: number;
};

export function rememberWorkerHandover(
    storage: Pick<Storage, 'setItem'>,
    intent: Omit<Intent, 'created'>,
    now = Date.now(),
) {
    try {
        storage.setItem(key, JSON.stringify({ ...intent, created: now }));
    } catch {
        /* Normal navigation remains available. */
    }
}

/** Consume once, including stale/invalid intents. Server-returned eligible cards remain authoritative. */
export function takeWorkerHandover(
    storage: Pick<Storage, 'getItem' | 'removeItem'>,
    driver: string,
    assignment: string,
    stock: string,
    now = Date.now(),
): Intent | null {
    try {
        const raw = storage.getItem(key);
        storage.removeItem(key);
        if (!raw) return null;
        const intent = JSON.parse(raw) as Intent;
        return intent.driver === driver &&
            intent.assignment === assignment &&
            intent.stock === stock &&
            typeof intent.stop === 'string' &&
            typeof intent.created === 'number' &&
            now >= intent.created &&
            now - intent.created <= 60000
            ? intent
            : null;
    } catch {
        return null;
    }
}

export function clearWorkerHandover(storage: Pick<Storage, 'removeItem'>) {
    try {
        storage.removeItem(key);
    } catch {
        /* Optional browser storage. */
    }
}

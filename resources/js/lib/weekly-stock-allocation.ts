export type AllocationLine = { net_type_id: string; quantity: number };

export type AllocationNetType = {
    net_type_id: string;
    type_name: string;
    unit_mfg_price: string;
    weekly_capacity: number;
    used: number;
    remaining: number;
};

export type AllocationErrors = Record<string, string[]>;

export type WeeklyStockWorkerAvailability = {
    capacity_percent: string;
    stock_id: string | null;
    nets: { net_type_id: string }[];
};

export function weeklyStockEmptyMessage(
    quantityWorkerIds: string[],
    workers: WeeklyStockWorkerAvailability[],
): string | null {
    if (quantityWorkerIds.length > 0) return null;

    const availableQualifiedWorkers = workers.filter(
        (worker) =>
            worker.nets.length > 0 && Number(worker.capacity_percent) > 0,
    );
    if (
        availableQualifiedWorkers.length > 0 &&
        availableQualifiedWorkers.every((worker) => worker.stock_id !== null)
    ) {
        return 'All eligible Workers have been assigned stocks for the upcoming week.';
    }

    return 'No Workers are currently eligible for stock planning this week.';
}

export type AllocationResponse = {
    status?:
        | 'allocated'
        | 'already_allocated'
        | 'stale_stock'
        | 'stale_rates'
        | 'generation_failed';
    errors?: AllocationErrors;
    itemsUrl?: string;
};

export function wholeQuantity(input: string, maximum: number): number | null {
    const quantity = Number(input);

    return /^[0-9]+$/.test(input) &&
        Number.isSafeInteger(quantity) &&
        quantity > 0 &&
        quantity <= maximum
        ? quantity
        : null;
}

const amount = new Intl.NumberFormat('en-LK');

export function rateInMinorUnits(rate: string): bigint {
    const [whole, fraction] = rate.split('.');

    return BigInt(whole) * 100n + BigInt(fraction);
}

export function formatValue(minorUnits: bigint): string {
    return `LKR ${amount.format(minorUnits / 100n)}.${String(minorUnits % 100n).padStart(2, '0')}`;
}

export async function postAllocation<T>(
    path: string,
    body: object,
    method: 'POST' | 'PATCH' = 'POST',
    additionalHeaders: Record<string, string> = {},
    signal?: AbortSignal,
): Promise<{ response: Response; data: T | null }> {
    const csrf = document.cookie
        .split(';')
        .map((cookie) => cookie.trim())
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='));
    const headers = new Headers({
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...additionalHeaders,
    });
    if (csrf) {
        headers.set(
            'X-XSRF-TOKEN',
            decodeURIComponent(csrf.slice('XSRF-TOKEN='.length)),
        );
    }

    const response = await fetch(path, {
        method,
        credentials: 'same-origin',
        redirect: 'manual',
        headers,
        body: JSON.stringify(body),
        signal,
    });

    return {
        response,
        data: (await response.json().catch(() => null)) as T | null,
    };
}

export function accessMessage(response: Response): string | null {
    if (
        response.status === 401 ||
        response.status === 419 ||
        response.type === 'opaqueredirect'
    ) {
        return 'Your session may have expired. Refresh the page or sign in again.';
    }
    if (response.status === 403) {
        return 'Your account can no longer access this allocation. Refresh to check your access.';
    }
    if (response.status === 404) {
        return 'Allocation is unavailable. Your zone assignment or feature access may have changed.';
    }

    return null;
}

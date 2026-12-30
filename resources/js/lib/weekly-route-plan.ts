export type RouteDraft = {
    key: string;
    route_name: string;
    name_automatic: boolean;
    worker_ids: string[];
    driver_id: string;
    vehicle_id?: string;
    stock_expected?: {
        outside_worker_id: string;
        stock_id: string;
        version: string;
    }[];
    assignment_id?: string;
    expected?: { route: string; assignment: string };
    saved_id?: string;
    uncertain?: boolean;
};

export function routeStopsCoveredOnce(
    drafts: RouteDraft[],
    eligibleWorkerIds: string[],
): boolean {
    const assigned = drafts.flatMap((draft) => draft.worker_ids);
    return (
        drafts.every((draft) => draft.worker_ids.length > 0) &&
        assigned.length === eligibleWorkerIds.length &&
        new Set(assigned).size === eligibleWorkerIds.length &&
        assigned.every((id) => eligibleWorkerIds.includes(id))
    );
}

export function reorderRouteStop(
    drafts: RouteDraft[],
    key: string,
    from: number,
    to: number,
): RouteDraft[] {
    const route = drafts.find((draft) => draft.key === key);
    if (
        !route ||
        from < 0 ||
        from >= route.worker_ids.length ||
        to < 0 ||
        to >= route.worker_ids.length
    ) {
        throw new Error(
            'Choose a stop and position within this Proposed route.',
        );
    }
    const workerIds = [...route.worker_ids];
    workerIds.splice(to, 0, workerIds.splice(from, 1)[0]);
    return drafts.map((draft) =>
        draft.key === key ? { ...draft, worker_ids: workerIds } : draft,
    );
}

export function assignRouteStop(
    drafts: RouteDraft[],
    destinationKey: string,
    workerId: string,
    eligibleWorkerIds: string[],
): RouteDraft[] {
    if (
        !eligibleWorkerIds.includes(workerId) ||
        !drafts.some((draft) => draft.key === destinationKey) ||
        drafts.some((draft) => draft.worker_ids.includes(workerId))
    ) {
        throw new Error(
            'Choose an unassigned eligible Worker and an editable route.',
        );
    }

    return drafts.map((draft) =>
        draft.key === destinationKey
            ? { ...draft, worker_ids: [...draft.worker_ids, workerId] }
            : draft,
    );
}

export function moveRouteStop(
    drafts: RouteDraft[],
    sourceKey: string,
    destinationKey: string,
    workerId: string,
    position: number,
): RouteDraft[] {
    const source = drafts.find((draft) => draft.key === sourceKey);
    const destination = drafts.find((draft) => draft.key === destinationKey);
    if (
        !source ||
        !destination ||
        sourceKey === destinationKey ||
        source.worker_ids.length < 2 ||
        !source.worker_ids.includes(workerId) ||
        destination.worker_ids.includes(workerId) ||
        position < 0 ||
        position > destination.worker_ids.length
    ) {
        throw new Error(
            'A stop can only move directly between different editable routes.',
        );
    }
    return drafts.map((draft) => {
        if (draft.key === sourceKey)
            return {
                ...draft,
                worker_ids: draft.worker_ids.filter((id) => id !== workerId),
            };
        if (draft.key === destinationKey) {
            const workerIds = [...draft.worker_ids];
            workerIds.splice(position, 0, workerId);
            return { ...draft, worker_ids: workerIds };
        }
        return draft;
    });
}

export function routeCoverage(
    drafts: RouteDraft[],
    quantities: Record<string, number>,
) {
    const used = new Set<string>();
    let total = 0;
    for (const draft of drafts) {
        for (const worker of draft.worker_ids) {
            if (used.has(worker))
                throw new Error(
                    'A Worker cannot appear in two routes for the same week.',
                );
            used.add(worker);
            total += quantities[worker] ?? 0;
        }
    }
    return {
        workers: Array.from(used),
        total,
        remaining: Object.entries(quantities)
            .filter(([id]) => !used.has(id))
            .reduce((sum, [, amount]) => sum + amount, 0),
    };
}

export function routeSavePayload(draft: RouteDraft, schedule: string) {
    return {
        route_name: draft.route_name,
        name_automatic: draft.name_automatic,
        worker_ids: draft.worker_ids,
        driver_id: draft.driver_id,
        schedule_date: schedule,
        ...(draft.vehicle_id ? { expected_vehicle_id: draft.vehicle_id } : {}),
        ...(draft.stock_expected
            ? {
                  stock_expected: draft.stock_expected.filter((stock) =>
                      draft.worker_ids.includes(stock.outside_worker_id),
                  ),
              }
            : {}),
        ...(draft.assignment_id ? { expected: draft.expected } : {}),
    };
}

export async function saveRoutePlan(
    drafts: RouteDraft[],
    save: (draft: RouteDraft) => Promise<string>,
    onSaved: (key: string, assignment: string) => void,
) {
    for (const draft of drafts) {
        if (draft.saved_id) continue;
        if (draft.uncertain)
            throw new Error(
                'A previous save has an unknown outcome. Review Weekly Routes before retrying it.',
            );
        const assignment = await save(draft);
        onSaved(draft.key, assignment);
    }
}
export type QuantityWorker = {
    user_id: string;
    nets: { net_type_id: string; remaining: number }[];
};

export type QuantityStock = {
    stock_id: string;
    outside_worker_id: string;
    net_type_id: string;
    planned_quantity: number;
    week_start_date: string;
    status: string;
    item_count: number;
};

export function weeklyQuantityBatch(
    workers: QuantityWorker[],
    stocks: QuantityStock[],
    inputs: Record<string, { net: string; quantity: string }>,
    maxQuantity: number,
) {
    if (workers.length === 0) return null;
    const entries = [];
    for (const worker of workers) {
        const stock = stocks.find(
            (entry) => entry.outside_worker_id === worker.user_id,
        );
        if (stock && (stock.status !== 'planned' || stock.item_count > 0))
            return null;
        const input = inputs[worker.user_id] ?? {
            net: stock?.net_type_id ?? '',
            quantity: stock ? String(stock.planned_quantity) : '',
        };
        const net = worker.nets.find(
            (entry) => entry.net_type_id === input.net,
        );
        const maximum = Math.min(
            maxQuantity,
            (net?.remaining ?? 0) +
                (stock?.net_type_id === input.net ? stock.planned_quantity : 0),
        );
        if (
            !net ||
            !/^\d+$/.test(input.quantity) ||
            Number(input.quantity) < 1 ||
            Number(input.quantity) > maximum
        )
            return null;
        entries.push({
            outside_worker_id: worker.user_id,
            net_type_id: input.net,
            planned_quantity: Number(input.quantity),
            stock_id: stock?.stock_id ?? null,
            ...(stock
                ? {
                      expected: {
                          outside_worker_id: stock.outside_worker_id,
                          net_type_id: stock.net_type_id,
                          planned_quantity: stock.planned_quantity,
                          week_start_date: stock.week_start_date,
                      },
                  }
                : {}),
        });
    }
    return entries;
}

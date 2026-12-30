import { useEffect, useRef, useState } from 'react';
import { Check, Expand, PackageCheck } from 'lucide-react';
import { toast } from 'sonner';
import RouteAssignmentController from '@/actions/App/Http/Controllers/Supervisor/RouteAssignmentController';
import StockAssignmentController from '@/actions/App/Http/Controllers/Supervisor/StockAssignmentController';
import AccountPanel from '@/components/accounts/account-panel';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { postAllocation } from '@/lib/weekly-stock-allocation';

export type ApprovalStock = {
    stock_id: string;
    outside_worker_id: string;
    worker_name: string;
    employee_code: string;
    net_type_id: string;
    type_name: string;
    week_start_date: string;
    planned_quantity: number;
    item_count: number;
    status: string;
    ready: boolean;
};

type Approval = {
    assignment: {
        route_name: string;
        driver_name: string;
        vehicle_number: string;
        schedule_date: string;
    };
    expected: { route: string; assignment: string };
    stocks: ApprovalStock[];
    ready: boolean;
};

async function readApproval<T>(url: string, signal?: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
        signal,
    });
    if (!response.headers.get('content-type')?.includes('application/json'))
        throw new Error('Reload and check your session before continuing.');
    const data = await response.json();
    if (!response.ok)
        throw new Error(
            data.errors
                ? Object.values(data.errors).flat().join(' ')
                : (data.message ?? 'Could not load approval details.'),
        );
    return data as T;
}

export function approvalStockVersion(stock: ApprovalStock) {
    return {
        outside_worker_id: stock.outside_worker_id,
        net_type_id: stock.net_type_id,
        planned_quantity: stock.planned_quantity,
        week_start_date: stock.week_start_date,
    };
}

export default function RouteApprovalPanel({
    assignmentId,
    onClose,
    onComplete,
}: {
    assignmentId: string;
    onClose: () => void;
    onComplete: () => void;
}) {
    const [data, setData] = useState<Approval | null>(null);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [reviewRequired, setReviewRequired] = useState(false);
    const [selected, setSelected] = useState<ApprovalStock | null>(null);
    const [confirmApproval, setConfirmApproval] = useState(false);
    const [confirmed, setConfirmed] = useState(false);
    const [numbers, setNumbers] = useState<{
        worker: string;
        values: string[];
    } | null>(null);
    const working = useRef(false);

    async function load(signal?: AbortSignal, expected?: Approval['expected']) {
        const next = await readApproval<Approval>(
            RouteAssignmentController.approval.url(assignmentId),
            signal,
        );
        if (signal?.aborted) return;
        if (
            expected &&
            (next.expected.route !== expected.route ||
                next.expected.assignment !== expected.assignment)
        ) {
            setReviewRequired(true);
            throw new Error(
                'This route changed. Close and reopen approval to review the current stops and Driver.',
            );
        }
        setData(next);
    }

    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal)
            .catch((failure: Error) => {
                if (!controller.signal.aborted) setError(failure.message);
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
        // A new panel is mounted for each selected route.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    async function submit(stock?: ApprovalStock) {
        if (
            !data ||
            working.current ||
            reviewRequired ||
            (!stock && (!data.ready || !confirmed))
        )
            return;
        working.current = true;
        setBusy(true);
        setError('');
        try {
            const { response, data: result } = await postAllocation<{
                errors?: Record<string, string[]>;
                message?: string;
            }>(
                stock
                    ? RouteAssignmentController.assignNets.url(assignmentId)
                    : RouteAssignmentController.approve.url(assignmentId),
                {
                    confirmed: true,
                    expected: data.expected,
                    ...(stock
                        ? {
                              stock_id: stock.stock_id,
                              stock_expected: approvalStockVersion(stock),
                          }
                        : {}),
                },
                'POST',
                { 'X-IOMDMS-Planning': 'guided' },
            );
            if (!response.ok || !result)
                throw new Error(
                    result?.errors
                        ? Object.values(result.errors).flat().join(' ')
                        : (result?.message ??
                              'The result could not be confirmed. Refresh before retrying.'),
                );
            if (stock) {
                setSelected(null);
                await load(undefined, data.expected);
                toast.success(
                    `Individual NETs assigned for ${stock.worker_name}.`,
                    { position: 'bottom-right' },
                );
            } else {
                toast.success('Route approved.', { position: 'bottom-right' });
                onComplete();
            }
        } catch (failure) {
            setError((failure as Error).message);
            setSelected(null);
            setConfirmApproval(false);
            setConfirmed(false);
            if (stock)
                await load(undefined, data.expected).catch(() =>
                    setReviewRequired(true),
                );
            else setReviewRequired(true);
        } finally {
            working.current = false;
            setBusy(false);
        }
    }

    async function viewNumbers(stock: ApprovalStock) {
        if (working.current) return;
        working.current = true;
        setBusy(true);
        setError('');
        try {
            const result = await readApproval<{
                nets: { unique_net_no: string }[];
            }>(StockAssignmentController.nets.url(stock.stock_id));
            setNumbers({
                worker: stock.worker_name,
                values: result.nets.map((net) => net.unique_net_no),
            });
        } catch (failure) {
            setError((failure as Error).message);
        } finally {
            working.current = false;
            setBusy(false);
        }
    }

    return (
        <>
            <AccountPanel
                open
                onOpenChange={(open) => {
                    if (!open && !busy) onClose();
                }}
                title="Approve & Assign NETs"
                description="Assign each route stock’s individual NETs before final approval. Each successful stock assignment is retained if another assignment fails."
                header={
                    data && (
                        <div className="space-y-1 text-sm">
                            <p className="font-semibold text-brand-blue">
                                {data.assignment.route_name}
                            </p>
                            <p className="text-ash-600">
                                {data.assignment.driver_name} ·{' '}
                                {data.assignment.vehicle_number}
                            </p>
                            <p className="text-ash-600">
                                {data.assignment.schedule_date
                                    .split('-')
                                    .reverse()
                                    .join('/')}
                            </p>
                        </div>
                    )
                }
                footer={
                    <>
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={onClose}
                        >
                            Close
                        </Button>
                        <Button
                            disabled={
                                busy ||
                                loading ||
                                reviewRequired ||
                                !data?.ready
                            }
                            onClick={() => {
                                setConfirmed(false);
                                setConfirmApproval(true);
                            }}
                        >
                            Approve Route
                        </Button>
                    </>
                }
            >
                {loading && <p role="status">Loading route stocks…</p>}
                {error && (
                    <p
                        role="alert"
                        className="rounded-lg bg-brand-red-light p-3 text-sm text-brand-red"
                    >
                        {error}
                    </p>
                )}
                {data && (
                    <>
                        <p className="text-sm text-ash-600">
                            {data.stocks.filter((stock) => stock.ready).length}{' '}
                            / {data.stocks.length} stocks ready for approval
                        </p>
                        {data.stocks.map((stock) => (
                            <article
                                key={stock.stock_id}
                                className="space-y-3 rounded-xl border border-ash-200 p-3"
                            >
                                <div>
                                    <p className="font-semibold text-brand-blue">
                                        {stock.worker_name}
                                    </p>
                                    <p className="text-xs text-ash-500">
                                        {stock.employee_code}
                                    </p>
                                </div>
                                <div className="grid grid-cols-2 gap-3 text-sm">
                                    <div>
                                        <p className="text-ash-500">NET Type</p>
                                        <p>{stock.type_name}</p>
                                    </div>
                                    <div>
                                        <p className="text-ash-500">
                                            Assigned / Required
                                        </p>
                                        <p>
                                            {stock.item_count} /{' '}
                                            {stock.planned_quantity}
                                        </p>
                                    </div>
                                </div>
                                {stock.ready ? (
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="inline-flex items-center gap-1 text-sm text-green-700">
                                            <Check
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                            NETs Assigned
                                        </span>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            disabled={busy}
                                            onClick={() =>
                                                void viewNumbers(stock)
                                            }
                                        >
                                            View NETs
                                            <Expand
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                        </Button>
                                    </div>
                                ) : stock.status === 'planned' &&
                                  stock.item_count === 0 ? (
                                    <Button
                                        size="sm"
                                        disabled={busy || reviewRequired}
                                        onClick={() => setSelected(stock)}
                                    >
                                        <PackageCheck
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        Assign Individual NETs
                                    </Button>
                                ) : (
                                    <p className="text-sm text-brand-red">
                                        This stock needs review before approval.
                                    </p>
                                )}
                            </article>
                        ))}
                    </>
                )}
            </AccountPanel>
            <Dialog
                open={selected !== null}
                onOpenChange={(open) => {
                    if (!open && !busy) setSelected(null);
                }}
            >
                <DialogContent className="application-shell bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>Assign Individual NETs?</DialogTitle>
                        <DialogDescription>
                            {selected?.worker_name} ·{' '}
                            {selected?.planned_quantity} {selected?.type_name}{' '}
                            NETs. This creates unique numbered items and locks
                            this stock’s quantity and NET type. It cannot be
                            undone.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => setSelected(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={busy}
                            onClick={() => selected && void submit(selected)}
                        >
                            Confirm NET Assignment
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog
                open={confirmApproval}
                onOpenChange={(open) => {
                    if (!busy) {
                        setConfirmApproval(open);
                        setConfirmed(false);
                    }
                }}
            >
                <DialogContent className="application-shell bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>Approve Route?</DialogTitle>
                        <DialogDescription>
                            All route stocks must have their complete individual
                            NET assignments. Approval locks the route structure.
                            It does not transfer custody or start the journey.
                        </DialogDescription>
                    </DialogHeader>
                    <label className="flex items-center gap-3 rounded-lg border border-ash-200 p-3 text-sm">
                        <input
                            type="checkbox"
                            className="size-4 accent-green-600"
                            checked={confirmed}
                            disabled={busy}
                            onChange={(event) =>
                                setConfirmed(event.target.checked)
                            }
                        />
                        I confirm this route and its NET assignments.
                    </label>
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => setConfirmApproval(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={
                                busy ||
                                !confirmed ||
                                !data?.ready ||
                                reviewRequired
                            }
                            onClick={() => void submit()}
                        >
                            {busy ? 'Approving…' : 'Confirm Approval'}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog
                open={numbers !== null}
                onOpenChange={(open) => {
                    if (!open) setNumbers(null);
                }}
            >
                <DialogContent className="application-shell bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>Assigned NETs</DialogTitle>
                        <DialogDescription>{numbers?.worker}</DialogDescription>
                    </DialogHeader>
                    <div className="account-dialog-scroll grid max-h-80 grid-cols-2 gap-2 overflow-y-auto">
                        {numbers?.values.map((number) => (
                            <p
                                key={number}
                                className="rounded-md bg-brand-blue-light p-2 font-mono text-sm"
                            >
                                {number}
                            </p>
                        ))}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

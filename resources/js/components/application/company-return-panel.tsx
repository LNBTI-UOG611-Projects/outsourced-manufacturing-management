import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import PreviousStockOffer, {
    type CollectionOfferContext,
} from '@/components/application/previous-stock-offer';
import CustodyReceiptHistory from '@/components/application/custody-receipt-history';
import type { CustodyReceipt } from '@/lib/custody-history';
import { deliveryDate } from '@/lib/driver-handovers';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';

export type CompanyReturnData = {
    available: boolean;
    arrived: boolean;
    settled: boolean;
    all_stops_completed: boolean;
    totals: {
        collected: number;
        with_driver: number;
        offered: number;
        pending: number;
        received: number;
        not_received: number;
    };
    stocks: (CollectionOfferContext & {
        worker_name: string;
        week_start: string;
        type_name: string;
        status: string;
        counts: {
            with_driver: number;
            pending: number;
            received: number;
            not_received: number;
        };
        history: CustodyReceipt[];
    })[];
};

export default function CompanyReturnPanel({
    data,
    assignment,
    canArrive = false,
    simulationAllowed = false,
    readOnly = false,
}: {
    data: CompanyReturnData;
    assignment: string;
    canArrive?: boolean;
    simulationAllowed?: boolean;
    readOnly?: boolean;
}) {
    const [confirm, setConfirm] = useState<'gps' | 'simulation' | null>(null);
    const [locating, setLocating] = useState(false);
    const [gpsError, setGpsError] = useState('');
    const form = useForm({
        confirmed: true,
        latitude: 0,
        longitude: 0,
        accuracy: 0,
        captured_at: '',
    });
    function arrival() {
        if (form.processing || locating) return;
        if (confirm === 'simulation') {
            form.post(`/driver/routes/${assignment}/simulate-company-arrival`, {
                preserveScroll: true,
                onSuccess: () => setConfirm(null),
            });
            return;
        }
        if (!navigator.geolocation) {
            setGpsError('GPS is unavailable in this browser.');
            return;
        }
        setLocating(true);
        setGpsError('');
        navigator.geolocation.getCurrentPosition(
            (position) => {
                setLocating(false);
                form.transform((values) => ({
                    ...values,
                    latitude: position.coords.latitude,
                    longitude: position.coords.longitude,
                    accuracy: position.coords.accuracy,
                    captured_at: new Date(position.timestamp).toISOString(),
                }));
                form.post(`/driver/routes/${assignment}/company-arrival`, {
                    preserveScroll: true,
                    onSuccess: () => setConfirm(null),
                });
            },
            () => {
                setLocating(false);
                setGpsError(
                    'Allow location access at the Company warehouse and retry GPS.',
                );
            },
            { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 },
        );
    }
    if (data.totals.collected === 0) return null;
    return (
        <section
            className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 text-brand-blue"
            aria-label="Company stock return"
        >
            <h2 className="font-semibold">Return Collected Stock to Company</h2>
            <dl className="grid grid-cols-2 gap-2 rounded-xl bg-ash-50 p-3 text-center text-xs sm:grid-cols-5">
                {(
                    [
                        ['With Driver', data.totals.with_driver],
                        ['Offered', data.totals.offered],
                        ['Pending', data.totals.pending],
                        ['Company Received', data.totals.received],
                        ['Not Received', data.totals.not_received],
                    ] as const
                ).map(([label, count]) => (
                    <div key={label}>
                        <dt>{label}</dt>
                        <dd className="mt-1 text-lg font-semibold">{count}</dd>
                    </div>
                ))}
            </dl>
            {!data.available && (
                <p
                    role="status"
                    className="rounded-lg bg-brand-red-light p-3 text-sm text-brand-red"
                >
                    Company return setup is pending the targeted database
                    migration. Existing custody is preserved.
                </p>
            )}
            {!readOnly && data.available && !data.arrived && canArrive && (
                <div className="flex flex-wrap gap-2">
                    <Button
                        disabled={form.processing || locating}
                        onClick={() => {
                            form.clearErrors();
                            setConfirm('gps');
                        }}
                    >
                        Confirm Company Arrival with GPS
                    </Button>
                    {simulationAllowed && (
                        <Button
                            variant="outline"
                            onClick={() => {
                                form.clearErrors();
                                setConfirm('simulation');
                            }}
                        >
                            Simulate Company Arrival — Test Mode
                        </Button>
                    )}
                </div>
            )}
            {!readOnly && data.available && !data.arrived && !canArrive && (
                <p className="text-xs text-ash-600">
                    Complete every Worker stop before confirming arrival at
                    Company.
                </p>
            )}
            {data.arrived && (
                <p className="text-xs text-ash-600">
                    Company arrival recorded. Company receipt is separate from
                    manufacturing-quality inspection.
                </p>
            )}
            {data.totals.not_received > 0 && (
                <p className="text-sm text-brand-red">
                    Not-received NETs remain Driver responsibility. Resolve the
                    missing-item report before a corrective offer; Finish
                    Journey requires physical Company receipt.
                </p>
            )}
            {Object.entries(form.errors).map(([key, error]) => (
                <p key={key} role="alert" className="text-sm text-brand-red">
                    {error}
                </p>
            ))}
            {data.stocks.map((stock) => (
                <article
                    key={stock.stock_id}
                    className="space-y-2 rounded-xl border border-ash-200 p-3 text-sm"
                >
                    <header className="flex flex-wrap justify-between gap-2">
                        <h3 className="font-semibold">{stock.worker_name}</h3>
                        <span className="rounded-lg bg-brand-blue-light px-2 py-1 text-xs">
                            {stock.status}
                        </span>
                    </header>
                    <p className="text-xs text-ash-600">
                        {stock.type_name} · Original week:{' '}
                        {deliveryDate(stock.week_start)}
                    </p>
                    <p className="text-xs">
                        With Driver: {stock.counts.with_driver} · Pending:{' '}
                        {stock.counts.pending} · Received:{' '}
                        {stock.counts.received} · Not received:{' '}
                        {stock.counts.not_received}
                    </p>
                    {!readOnly &&
                        data.available &&
                        data.arrived &&
                        canArrive && (
                            <PreviousStockOffer
                                context={stock}
                                purpose="return"
                            />
                        )}
                    <details className="rounded-lg border border-ash-200 p-3">
                        <summary className="cursor-pointer font-medium">
                            Return History
                        </summary>
                        <CustodyReceiptHistory receipts={stock.history} />
                    </details>
                </article>
            ))}
            <Dialog
                open={confirm !== null}
                onOpenChange={(open) =>
                    !open && !locating && !form.processing && setConfirm(null)
                }
            >
                <DialogContent className="application-shell rounded-2xl border-ash-200 bg-white text-brand-blue">
                    <DialogHeader>
                        <DialogTitle>
                            {confirm === 'simulation'
                                ? 'Simulate Company arrival — Test Mode'
                                : 'Confirm Company arrival'}
                        </DialogTitle>
                        <DialogDescription>
                            {confirm === 'simulation'
                                ? 'Local demo only. This records simulated arrival without GPS telemetry.'
                                : 'Confirm at the Company warehouse. A fresh GPS reading within 100 m and accuracy of 50 m or better is required.'}
                        </DialogDescription>
                    </DialogHeader>
                    {gpsError && (
                        <p role="alert" className="text-sm text-brand-red">
                            {gpsError}
                        </p>
                    )}
                    {Object.entries(form.errors).map(([key, error]) => (
                        <p
                            key={key}
                            role="alert"
                            className="text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button
                            variant="destructive"
                            disabled={locating || form.processing}
                            onClick={() => setConfirm(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={locating || form.processing}
                            onClick={arrival}
                        >
                            {locating
                                ? 'Reading GPS…'
                                : form.processing
                                  ? 'Confirming…'
                                  : 'Confirm Arrival'}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </section>
    );
}

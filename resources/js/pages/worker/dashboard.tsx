import { Head, Link, usePage } from '@inertiajs/react';
import { PackageCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { ReceiptOffer } from '@/components/application/pending-stock-receipts';
import type { ManufacturingSummary } from '@/lib/worker-manufacturing';
export default function Dashboard() {
    const summary = usePage<{
        manufacturingSummary?: ManufacturingSummary | null;
    }>().props.manufacturingSummary;
    const pending =
        usePage<{ pendingStockReceipts?: ReceiptOffer[] }>().props
            .pendingStockReceipts ?? [];
    return (
        <div className="space-y-4">
            <Head title="Worker Home" />
            <h1 className="text-2xl font-semibold text-brand-blue">Home</h1>
            <section className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 text-brand-blue sm:p-5">
                <h2 className="flex items-center gap-2 font-semibold">
                    <PackageCheck className="size-5" />
                    Stock Custody
                </h2>
                <p className="text-sm text-ash-600">
                    {pending.length} pending{' '}
                    {pending.length === 1 ? 'receipt' : 'receipts'}. Review NETs
                    offered by your Driver.
                </p>
                <Button
                    asChild
                    className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                >
                    <Link href="/worker/stock-custody">View Stock Custody</Link>
                </Button>
            </section>
            <section className="space-y-3 rounded-2xl border border-ash-200 bg-white p-4 text-brand-blue sm:p-5">
                <h2 className="font-semibold">My Manufacturing</h2>
                <p className="text-xs text-ash-600">Current delivery week</p>
                {summary && 'received' in summary ? (
                    <dl className="grid grid-cols-2 gap-3 text-sm">
                        {[
                            ['NETs received', summary.received],
                            ['In progress', summary.in_progress],
                            ['Completed', summary.completed],
                            [
                                'Awaiting Driver collection',
                                summary.awaiting_collection ?? 0,
                            ],
                            ['Problems', summary.blocked],
                        ].map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-xs text-ash-600">
                                    {label}
                                </dt>
                                <dd className="font-semibold">{value}</dd>
                            </div>
                        ))}
                    </dl>
                ) : (
                    <p className="text-sm text-ash-600">
                        Manufacturing setup is pending.
                    </p>
                )}
                <Button
                    asChild
                    className="bg-brand-blue text-white hover:bg-brand-blue-hover"
                >
                    <Link href="/worker/my-nets">Continue Manufacturing</Link>
                </Button>
            </section>
        </div>
    );
}

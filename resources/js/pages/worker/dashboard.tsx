import { Head, Link, usePage } from '@inertiajs/react';
import { PackageCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { ReceiptOffer } from '@/components/application/pending-stock-receipts';
export default function Dashboard() {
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
        </div>
    );
}

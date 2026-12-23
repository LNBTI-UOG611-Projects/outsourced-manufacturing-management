import { Head } from '@inertiajs/react';
import PendingStockReceipts from '@/components/application/pending-stock-receipts';
export default function Dashboard() {
    return (
        <>
            <Head title="Worker dashboard" />
            <PendingStockReceipts />
            <h1 className="sr-only">Worker dashboard</h1>
        </>
    );
}

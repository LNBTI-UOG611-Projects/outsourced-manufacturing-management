import DistributionWorkspace, {
    type DistributionWorkspaceProps,
} from '@/components/manufacturing/distribution-workspace';

import PendingStockReceipts from '@/components/application/pending-stock-receipts';

export default function Workspace(props: DistributionWorkspaceProps) {
    return (
        <div className="grid gap-5">
            <PendingStockReceipts />
            <DistributionWorkspace {...props} mode="driver" />
        </div>
    );
}

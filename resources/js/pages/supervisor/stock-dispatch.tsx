import DistributionWorkspace, {
    type DistributionWorkspaceProps,
} from '@/components/manufacturing/distribution-workspace';

export default function Workspace(props: DistributionWorkspaceProps) {
    return <DistributionWorkspace {...props} mode="supervisor" />;
}

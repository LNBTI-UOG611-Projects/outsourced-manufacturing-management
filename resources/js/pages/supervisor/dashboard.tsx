import ProductionDashboard, {
    type ProductionDashboardProps,
} from '@/components/manufacturing/production-dashboard';

export default function Dashboard(props: ProductionDashboardProps) {
    return <ProductionDashboard {...props} manager={false} />;
}

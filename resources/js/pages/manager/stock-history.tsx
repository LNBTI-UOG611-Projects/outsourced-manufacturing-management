import StockHistory, {
    type StockHistoryProps,
} from '@/components/manufacturing/stock-history';

export default function ManagerStockHistory(props: StockHistoryProps) {
    return (
        <StockHistory key={JSON.stringify(props.filters)} {...props} manager />
    );
}

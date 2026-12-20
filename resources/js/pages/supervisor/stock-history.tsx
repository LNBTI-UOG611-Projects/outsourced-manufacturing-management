import StockHistory, {
    type StockHistoryProps,
} from '@/components/manufacturing/stock-history';

export default function SupervisorStockHistory(props: StockHistoryProps) {
    return (
        <StockHistory
            key={JSON.stringify(props.filters)}
            {...props}
            manager={false}
        />
    );
}

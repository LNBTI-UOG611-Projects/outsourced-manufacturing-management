import ProductionItemDetails, {
    type ProductionItemDetailsProps,
} from '@/components/manufacturing/production-item-details';

export default function ProductionItem(props: ProductionItemDetailsProps) {
    return <ProductionItemDetails {...props} manager={false} />;
}

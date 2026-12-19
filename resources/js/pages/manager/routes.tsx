import RouteRegistry, {
    type RouteRegistryProps,
} from '@/components/application/route-registry';

export default function Routes(props: RouteRegistryProps) {
    return <RouteRegistry {...props} supervisor={false} />;
}

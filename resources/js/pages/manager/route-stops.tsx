import RouteStops, {
    type RouteStopsProps,
} from '@/components/application/route-stops';

export default function RouteStopsPage(props: RouteStopsProps) {
    return (
        <RouteStops
            key={`${props.route.route_id}:${props.route.version}`}
            {...props}
            supervisor={false}
        />
    );
}

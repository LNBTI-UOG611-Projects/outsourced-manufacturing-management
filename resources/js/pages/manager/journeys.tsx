import JourneyRegistry, {
    type JourneyProps,
} from '@/components/application/journey-registry';

export default function Journeys(props: JourneyProps) {
    return <JourneyRegistry {...props} supervisor={false} />;
}

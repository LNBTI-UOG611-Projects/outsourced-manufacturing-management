import VehicleRegistry, {
    type RegistryProps,
} from '@/components/application/vehicle-registry';

export default function Vehicles(props: RegistryProps) {
    return <VehicleRegistry {...props} role="supervisor" />;
}

import { BadgeCheck, CircleAlert } from 'lucide-react';

export default function VerificationIcon({
    verified,
    className = 'size-4',
}: {
    verified: boolean;
    className?: string;
}) {
    return verified ? (
        <BadgeCheck
            aria-hidden="true"
            className={`shrink-0 fill-brand-blue text-white ${className}`}
        />
    ) : (
        <CircleAlert
            aria-hidden="true"
            className={`shrink-0 fill-orange-700 text-white ${className}`}
        />
    );
}

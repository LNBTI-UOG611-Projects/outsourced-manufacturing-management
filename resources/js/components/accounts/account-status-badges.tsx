import { Check } from 'lucide-react';

export default function AccountStatusBadges({
    status,
    verified,
}: {
    status: string;
    verified: boolean;
}) {
    return (
        <div className="flex flex-wrap gap-2">
            <span
                className={`inline-flex rounded-md px-2.5 py-1 text-xs font-medium ${status === 'active' ? 'bg-green-50 text-green-700' : 'bg-brand-red-light text-brand-red'}`}
            >
                {status === 'active' ? 'Active' : 'Deactivated'}
            </span>
            <span
                className={`inline-flex items-center gap-1 rounded-md px-2.5 py-1 text-xs font-medium ${verified ? 'bg-green-50 text-green-700' : 'bg-brand-red-light text-brand-red'}`}
            >
                {verified && <Check aria-hidden="true" className="size-4" />}
                {verified ? 'Verified' : 'Not verified'}
            </span>
        </div>
    );
}

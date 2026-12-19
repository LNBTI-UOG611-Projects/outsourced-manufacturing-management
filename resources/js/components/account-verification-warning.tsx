import { Link, usePage } from '@inertiajs/react';
import { TriangleAlert, ChevronRight } from 'lucide-react';
import { edit } from '@/routes/profile';

export default function AccountVerificationWarning() {
    const { auth } = usePage().props;
    const page = usePage();
    if (
        !auth.user.account_verification_required ||
        page.url.split('?')[0] === edit.url()
    ) {
        return null;
    }

    return (
        <Link
            href={edit()}
            className="mb-5 flex items-center gap-3 rounded-lg border border-brand-red/20 bg-brand-red-light px-4 py-3 text-sm font-medium text-brand-red focus-visible:outline-2 focus-visible:outline-brand-red"
        >
            <TriangleAlert aria-hidden="true" className="size-5 shrink-0" />
            <span className="flex-1">
                Account verification required. Complete your profile.
            </span>
            <ChevronRight aria-hidden="true" className="size-4" />
        </Link>
    );
}

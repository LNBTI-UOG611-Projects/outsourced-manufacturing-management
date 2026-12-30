import { useState } from 'react';
import VerificationIcon from '@/components/accounts/verification-icon';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import type { VerificationCheck } from '@/lib/account-verification';

export function VerificationSummary({
    verified,
    checks,
}: {
    verified: boolean;
    checks: VerificationCheck[];
}) {
    const missing = checks.filter((check) => !check.done);
    return (
        <div className="space-y-2 text-sm">
            <p
                className={`flex items-center gap-1.5 font-semibold ${verified ? 'text-green-700' : 'text-orange-700'}`}
            >
                <VerificationIcon verified={verified} />
                {verified ? 'Verified' : 'Not Verified'}
            </p>
            {missing.length > 0 ? (
                <ul className="space-y-1 text-ash-600">
                    {missing.map((check) => (
                        <li key={check.label}>{check.reason}</li>
                    ))}
                </ul>
            ) : (
                <p className="text-ash-600">
                    All required verification steps are complete.
                </p>
            )}
        </div>
    );
}

export default function AccountVerificationIndicator({
    verified,
    checks,
    name,
}: {
    verified: boolean;
    checks: VerificationCheck[];
    name: string;
}) {
    const [open, setOpen] = useState(false);
    return (
        <Tooltip open={open} onOpenChange={setOpen}>
            <TooltipTrigger asChild>
                <button
                    type="button"
                    aria-label={`${name}: ${verified ? 'Verified' : 'Not Verified'} — verification details`}
                    onClick={() => setOpen((value) => !value)}
                    className={`absolute -right-1 -bottom-1 rounded-full bg-white p-0.5 shadow-sm ring-2 ring-white focus-visible:outline-2 focus-visible:outline-brand-blue ${verified ? 'text-brand-blue' : 'text-orange-700'}`}
                >
                    <VerificationIcon verified={verified} className="size-6" />
                </button>
            </TooltipTrigger>
            <TooltipContent
                side="bottom"
                sideOffset={8}
                hideArrow
                className="z-[60] max-w-72 rounded-lg border border-ash-200 bg-white p-3 text-soft-black shadow-xl"
            >
                <VerificationSummary verified={verified} checks={checks} />
            </TooltipContent>
        </Tooltip>
    );
}

import { usePage } from '@inertiajs/react';
export default function BusinessClockBanner({
    compact = false,
}: {
    compact?: boolean;
}) {
    const { businessClock } = usePage<{
        businessClock?: {
            simulated: boolean;
            effective_at: string;
            error?: string | null;
            write_block_reason?: string | null;
        } | null;
    }>().props;
    if (!businessClock?.simulated && !businessClock?.error) return null;
    return (
        <aside
            role="status"
            className={
                compact
                    ? 'mb-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-950'
                    : 'mb-4 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950'
            }
        >
            <p className="font-bold">
                {businessClock.simulated
                    ? 'SIMULATED TIME - TEST MODE'
                    : 'TEST CLOCK DISABLED'}
            </p>
            <p>
                {businessClock.simulated
                    ? new Intl.DateTimeFormat('en-GB', {
                          dateStyle: 'medium',
                          timeStyle: 'medium',
                          timeZone: 'Asia/Colombo',
                      }).format(new Date(businessClock.effective_at)) +
                      ' / Asia/Colombo'
                    : businessClock.error}
            </p>
            {businessClock.write_block_reason && (
                <p className="mt-1 text-xs">
                    {businessClock.write_block_reason}
                </p>
            )}
        </aside>
    );
}

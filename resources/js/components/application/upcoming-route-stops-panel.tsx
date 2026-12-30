import { CalendarDays } from 'lucide-react';
import AccountPanel from '@/components/accounts/account-panel';
import { Button } from '@/components/ui/button';
import { inclusiveDeliveryWeek } from '@/lib/driver-handovers';

export type UpcomingRouteStop = {
    user_id: string;
    name: string;
    employee_code: string;
    latitude: number | string | null;
    longitude: number | string | null;
    net_count: number;
    handing_over: { type_name: string; quantity: number }[];
    collecting: { type_name: string; quantity: number }[];
};

function formatDate(value: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${value}T00:00:00Z`));
}

function ObligationLine({
    items,
    collecting,
}: {
    items: UpcomingRouteStop['handing_over'];
    collecting?: boolean;
}) {
    return (
        <p className="flex min-w-0 items-start gap-1.5 text-sm leading-5">
            <span
                aria-hidden="true"
                className={`mt-1.5 size-2 shrink-0 rounded-full ${collecting ? 'bg-brand-blue' : 'bg-green-600'}`}
            />
            <span className="shrink-0 font-medium text-brand-blue">
                {collecting ? 'Collection:' : 'Handover:'}
            </span>
            <span className="min-w-0 text-ash-700 tabular-nums">
                {items.length === 0
                    ? 'None (0 NETs)'
                    : items
                          .map(
                              (item) =>
                                  `${item.type_name} (${item.quantity} NETs)`,
                          )
                          .join(', ')}
            </span>
        </p>
    );
}

export default function UpcomingRouteStopsPanel({
    period,
    stops,
    onClose,
}: {
    period: { start: string; end: string } | null;
    stops: UpcomingRouteStop[];
    onClose: () => void;
}) {
    const deliveryWeek = period ? inclusiveDeliveryWeek(period) : null;

    return (
        <AccountPanel
            open
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
            title="Plan Upcoming Week Routes"
            description="Review upcoming deliveries and previous-week collections."
            wide
            header={
                deliveryWeek && (
                    <div className="inline-flex items-center gap-3 rounded-lg bg-brand-blue-light px-3 py-2 text-brand-blue">
                        <CalendarDays
                            aria-hidden="true"
                            className="size-5 shrink-0"
                        />
                        <div>
                            <p className="text-xs text-ash-600">
                                Upcoming delivery week
                            </p>
                            <p className="text-sm font-medium tabular-nums">
                                {formatDate(deliveryWeek.start)} –{' '}
                                {formatDate(deliveryWeek.end)}
                            </p>
                        </div>
                    </div>
                )
            }
            footer={
                <Button variant="outline" onClick={onClose}>
                    Close
                </Button>
            }
        >
            {stops.length === 0 ? (
                <p
                    role="status"
                    className="rounded-xl bg-ash-100 p-5 text-sm text-ash-600"
                >
                    No deliveries or collections are required for the upcoming
                    week.
                </p>
            ) : (
                <div className="grid gap-3 sm:grid-cols-2">
                    {stops.map((stop) => (
                        <article
                            key={stop.user_id}
                            className="min-w-0 space-y-2 rounded-xl border border-ash-200 bg-white p-3"
                        >
                            <div>
                                <h2 className="leading-5 font-semibold text-brand-blue">
                                    {stop.name}
                                </h2>
                                <p className="text-xs text-ash-600">
                                    {stop.employee_code}
                                </p>
                            </div>
                            <div className="space-y-1">
                                <ObligationLine items={stop.handing_over} />
                                <ObligationLine
                                    items={stop.collecting}
                                    collecting
                                />
                            </div>
                        </article>
                    ))}
                </div>
            )}
        </AccountPanel>
    );
}

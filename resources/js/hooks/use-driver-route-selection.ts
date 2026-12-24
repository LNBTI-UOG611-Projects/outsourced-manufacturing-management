import { useEffect } from 'react';
import { usePage } from '@inertiajs/react';
import type { DriverJourneyFilters } from '@/types/driver-journey';
import { driverSelectionKey } from '@/lib/driver-navigation';
export { driverSelectionKey } from '@/lib/driver-navigation';

// Persistence only: restoring selection must never launch a second competing visit.
export function useDriverRouteSelection(filters: DriverJourneyFilters) {
    const { props } = usePage<{ auth: { user: { user_id: string } } }>();
    const id = props.auth.user.user_id;
    useEffect(() => {
        try {
            sessionStorage.setItem(
                driverSelectionKey(id),
                JSON.stringify({
                    week: filters.week,
                    week_start: filters.week_start,
                    assignment: filters.assignment,
                }),
            );
        } catch {
            /* Optional browser storage may be blocked. */
        }
    }, [id, filters.week, filters.week_start, filters.assignment]);
}

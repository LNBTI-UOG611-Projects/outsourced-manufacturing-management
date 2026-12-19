import { Form, Head, Link } from '@inertiajs/react';
import DriverJourneyCard, {
    journeyStatuses,
    type Journey,
} from '@/components/application/driver-journey-card';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/driver/routes';

export default function Routes({
    journeys,
    filters,
    today,
}: {
    journeys: {
        data: Journey[];
        current_page: number;
        last_page: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { date: string; status: string };
    today: string;
}) {
    return (
        <div className="grid min-w-0 gap-4">
            <Head title="My Routes" />
            <h1 className="text-2xl font-bold text-brand-blue">My Routes</h1>
            <Form
                action={index()}
                key={JSON.stringify(filters)}
                className="grid min-w-0 gap-3 rounded-xl border border-ash-200 bg-white p-4"
            >
                {({ errors }) => (
                    <>
                        <div className="grid min-w-0 gap-1 sm:grid-cols-2 sm:gap-3">
                            <div className="grid min-w-0 gap-1">
                                <Label htmlFor="driver-date">
                                    Scheduled date
                                </Label>
                                <Input
                                    id="driver-date"
                                    name="date"
                                    type="date"
                                    defaultValue={filters.date}
                                    className="min-h-11 w-full min-w-0"
                                />
                                <InputError message={errors.date} />
                            </div>
                            <div className="grid min-w-0 gap-1">
                                <Label htmlFor="driver-status">Status</Label>
                                <select
                                    id="driver-status"
                                    name="status"
                                    defaultValue={filters.status}
                                    className="min-h-11 w-full min-w-0 rounded-md border border-ash-300 bg-white px-2 text-sm"
                                >
                                    <option value="">All statuses</option>
                                    {Object.entries(journeyStatuses).map(
                                        ([value, label]) => (
                                            <option key={value} value={value}>
                                                {label}
                                            </option>
                                        ),
                                    )}
                                </select>
                                <InputError message={errors.status} />
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button className="min-h-11 bg-brand-blue text-white hover:bg-brand-blue-hover">
                                Apply filters
                            </Button>
                            <Button
                                asChild
                                variant="outline"
                                className="min-h-11"
                            >
                                <Link href={index()}>Clear filters</Link>
                            </Button>
                        </div>
                    </>
                )}
            </Form>
            <section aria-label="Assigned journeys" className="grid gap-3">
                <h2 className="sr-only">Assigned journeys</h2>
                {journeys.data.map((journey) => (
                    <DriverJourneyCard
                        key={journey.assign_id}
                        journey={journey}
                        today={today}
                    />
                ))}
                {!journeys.data.length && (
                    <p className="rounded-lg border border-ash-200 bg-white p-4 text-ash-500">
                        No journeys match these filters.
                    </p>
                )}
            </section>
            {journeys.last_page > 1 && (
                <nav
                    aria-label="Journey pages"
                    className="flex flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <p>
                        Page {journeys.current_page} of {journeys.last_page}
                    </p>
                    <div className="flex gap-2">
                        {journeys.prev_page_url && (
                            <Button
                                asChild
                                variant="outline"
                                className="min-h-11"
                            >
                                <Link href={journeys.prev_page_url}>
                                    Previous
                                </Link>
                            </Button>
                        )}
                        {journeys.next_page_url && (
                            <Button
                                asChild
                                variant="outline"
                                className="min-h-11"
                            >
                                <Link href={journeys.next_page_url}>Next</Link>
                            </Button>
                        )}
                    </div>
                </nav>
            )}
        </div>
    );
}

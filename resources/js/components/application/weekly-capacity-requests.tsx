import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { CalendarDays } from 'lucide-react';
import DirectoryPage from '@/components/application/directory-page';
import AccountPanel from '@/components/accounts/account-panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import { store } from '@/routes/worker/weekly-capacity-requests';
import { decide } from '@/routes/supervisor/weekly-capacity-requests';

type CapacityRequest = {
    request_id: string;
    worker_name: string;
    week_start_date: string;
    requested_capacity_percent: string;
    reason: string;
    status: string;
};
type Props = {
    supervisor: boolean;
    notice?: string | null;
    period: { start: string; end: string };
    requests: {
        data: CapacityRequest[];
        prev_page_url: string | null;
        next_page_url: string | null;
        current_page: number;
        last_page: number;
        total: number;
    };
};

export default function WeeklyCapacityRequests({
    supervisor,
    notice,
    period,
    requests,
}: Props) {
    const form = useForm({
        week_start_date: period.start,
        requested_capacity_percent: '100.00',
        reason: '',
    });
    const review = useForm({ confirmed: false });
    const [target, setTarget] = useState<{
        request: CapacityRequest;
        decision: 'approved' | 'rejected';
    } | null>(null);
    return (
        <DirectoryPage className="text-brand-blue">
            <Head title="Weekly Capacity Requests" />
            <h1 className="text-2xl font-semibold sm:text-3xl">
                Weekly Capacity Requests
            </h1>
            {notice && (
                <p
                    role="status"
                    className="rounded-lg bg-green-50 p-3 text-sm text-green-700"
                >
                    {notice}
                </p>
            )}
            {!supervisor && (
                <form
                    className="space-y-4 rounded-xl border border-ash-200 bg-white p-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform((data) => ({
                            ...data,
                            week_start_date: period.start,
                        }));
                        form.post(store.url(), {
                            preserveScroll: true,
                            onSuccess: () => form.reset('reason'),
                        });
                    }}
                >
                    <p className="flex items-center gap-2 text-sm">
                        <CalendarDays className="size-4" />
                        Upcoming week beginning {period.start}
                    </p>
                    <div className="max-w-xs space-y-1">
                        <Label htmlFor="capacity-percent">
                            Available weekly capacity (%)
                        </Label>
                        <Input
                            id="capacity-percent"
                            type="number"
                            min="0"
                            max="100"
                            step="0.01"
                            required
                            value={form.data.requested_capacity_percent}
                            onChange={(event) =>
                                form.setData(
                                    'requested_capacity_percent',
                                    event.target.value,
                                )
                            }
                        />
                    </div>
                    <p className="text-xs text-ash-600">
                        0% unavailable · 1–99.99% reduced · 100% normal. One
                        unavailable day out of seven: 85.71%.
                    </p>
                    <div className="space-y-1">
                        <Label htmlFor="capacity-reason">Reason</Label>
                        <textarea
                            id="capacity-reason"
                            required
                            maxLength={1000}
                            value={form.data.reason}
                            onChange={(event) =>
                                form.setData('reason', event.target.value)
                            }
                            className="min-h-24 w-full rounded-md border border-ash-200 bg-white p-3 text-sm"
                        />
                    </div>
                    {Object.entries(form.errors).map(([key, error]) => (
                        <p
                            key={key}
                            role="alert"
                            className="text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                    <Button disabled={form.processing}>Submit Request</Button>
                </form>
            )}
            <section
                aria-label="Capacity request history"
                className="application-results grid gap-4 md:grid-cols-2"
            >
                {requests.data.map((request) => (
                    <article
                        key={request.request_id}
                        className="space-y-3 rounded-xl border border-ash-200 bg-white p-4"
                    >
                        <div className="flex items-start justify-between gap-3">
                            <h2 className="font-semibold">
                                {request.worker_name}
                            </h2>
                            <span
                                className={`rounded-md px-2 py-1 text-xs font-medium capitalize ${request.status === 'approved' ? 'bg-green-50 text-green-700' : request.status === 'rejected' ? 'bg-brand-red-light text-brand-red' : 'bg-brand-blue-light text-brand-blue'}`}
                            >
                                {request.status}
                            </span>
                        </div>
                        <p className="text-sm text-ash-600">
                            Week beginning {request.week_start_date}
                        </p>
                        <p className="font-semibold">
                            {request.requested_capacity_percent}% available
                            capacity
                        </p>
                        <p className="text-sm wrap-break-word">
                            {request.reason}
                        </p>
                        {supervisor &&
                            request.status === 'pending' &&
                            request.week_start_date === period.start && (
                                <div className="flex gap-2">
                                    <Button
                                        onClick={() => {
                                            review.reset();
                                            review.clearErrors();
                                            setTarget({
                                                request,
                                                decision: 'approved',
                                            });
                                        }}
                                    >
                                        Approve
                                    </Button>
                                    <Button
                                        variant="destructive"
                                        onClick={() => {
                                            review.reset();
                                            review.clearErrors();
                                            setTarget({
                                                request,
                                                decision: 'rejected',
                                            });
                                        }}
                                    >
                                        Reject
                                    </Button>
                                </div>
                            )}
                    </article>
                ))}
            </section>
            {requests.data.length === 0 && (
                <p className="rounded-xl border border-ash-200 bg-white p-6 text-ash-600">
                    No weekly capacity requests.
                </p>
            )}
            <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                <p>
                    {requests.total} requests · Page {requests.current_page} of{' '}
                    {requests.last_page}
                </p>
                <div className="flex gap-2">
                    {requests.prev_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={requests.prev_page_url}>Previous</Link>
                        </Button>
                    )}
                    {requests.next_page_url && (
                        <Button variant="outline" asChild>
                            <Link href={requests.next_page_url}>Next</Link>
                        </Button>
                    )}
                </div>
            </div>
            <AccountPanel
                open={target !== null}
                onOpenChange={(open) => {
                    if (!open && !review.processing) setTarget(null);
                }}
                title={
                    target?.decision === 'approved'
                        ? 'Approve Capacity Request'
                        : 'Reject Capacity Request'
                }
                description="Review this Worker’s weekly capacity request."
                footer={
                    <>
                        <Button
                            variant="outline"
                            disabled={review.processing}
                            onClick={() => setTarget(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            disabled={
                                !review.data.confirmed || review.processing
                            }
                            onClick={() => {
                                if (target)
                                    review.post(
                                        decide.url({
                                            capacityRequest:
                                                target.request.request_id,
                                            decision: target.decision,
                                        }),
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => {
                                                setTarget(null);
                                                router.reload({
                                                    only: ['requests'],
                                                });
                                            },
                                        },
                                    );
                            }}
                        >
                            Confirm
                        </Button>
                    </>
                }
            >
                {target && (
                    <div className="space-y-3">
                        <p className="font-semibold">
                            {target.request.worker_name}
                        </p>
                        <p>Week beginning {target.request.week_start_date}</p>
                        <p>
                            {target.request.requested_capacity_percent}%
                            available capacity
                        </p>
                        <p className="text-sm wrap-break-word">
                            {target.request.reason}
                        </p>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={review.data.confirmed}
                                onCheckedChange={(value) =>
                                    review.setData('confirmed', value === true)
                                }
                            />
                            I confirm this decision
                        </label>
                    </div>
                )}
                {Object.entries(review.errors).map(([key, error]) => (
                    <p
                        key={key}
                        role="alert"
                        className="text-sm text-brand-red"
                    >
                        {error}
                    </p>
                ))}
            </AccountPanel>
        </DirectoryPage>
    );
}

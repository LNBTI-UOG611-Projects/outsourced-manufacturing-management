import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { CalendarDays, ChevronDown, Plus } from 'lucide-react';
import DirectoryPage from '@/components/application/directory-page';
import AccountPanel from '@/components/accounts/account-panel';
import ResponsiveFormPanel from '@/components/accounts/responsive-form-panel';
import AccountSearchInput from '@/components/accounts/account-search-input';
import { AccountFilterChip } from '@/components/accounts/account-filter-chips';
import { Button } from '@/components/ui/button';
import { Slider } from '@/components/ui/slider';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogFooter,
} from '@/components/ui/dialog';
import { deliveryWeekRange } from '@/lib/driver-handovers';
import {
    capacityWeekPeriod,
    capacityRequestTime,
    canReviewCapacityRequest,
    capacitySliderValue,
    requestedCapacity,
} from '@/lib/capacity-request-display';
import {
    index as workerIndex,
    store,
    cancel,
} from '@/routes/worker/weekly-capacity-requests';
import {
    index as supervisorIndex,
    decide,
    decideSelected,
} from '@/routes/supervisor/weekly-capacity-requests';

type Status = 'all' | 'pending' | 'approved' | 'rejected' | 'cancelled';
type WeekFilter = 'all' | 'previous' | 'current' | 'upcoming';
type CapacityRequest = {
    request_id: string;
    worker_name: string;
    employee_code: string;
    week_start_date: string;
    requested_capacity_percent: string;
    reason: string;
    status: Exclude<Status, 'all'>;
    requested_at: string;
    reviewed_by: string | null;
    reviewer_name: string | null;
    reviewed_at: string | null;
};
type Props = {
    supervisor: boolean;
    notice?: string | null;
    zoneWarning?: string | null;
    period: { start: string; end: string };
    filters: { search: string; status: Status; week?: WeekFilter };
    counts: Record<Status, number>;
    requests: {
        data: CapacityRequest[];
        prev_page_url: string | null;
        next_page_url: string | null;
        current_page: number;
        last_page: number;
        total: number;
    };
};
const labels: Record<Status, string> = {
    all: 'All',
    pending: 'Pending',
    approved: 'Approved',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
};
const statusFilters: Status[] = ['all', 'pending', 'approved', 'rejected'];
const approvalButton =
    'bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover';
const percentage = (value: string) =>
    `${Number(value).toLocaleString('en-GB', { maximumFractionDigits: 2 })}%`;

function CapacityRing({ value }: { value: string }) {
    const percent = Math.max(0, Math.min(100, Number(value)));
    const circumference = 106.81;
    return (
        <div
            className="flex shrink-0 flex-col items-center gap-1"
            role="img"
            aria-label={`Available capacity: ${percentage(value)}`}
        >
            <div className="relative size-20">
                <svg
                    viewBox="0 0 40 40"
                    className="size-full -rotate-90"
                    aria-hidden="true"
                >
                    <circle
                        cx="20"
                        cy="20"
                        r="17"
                        fill="none"
                        stroke="currentColor"
                        strokeWidth="3"
                        className="text-ash-100"
                    />
                    <circle
                        cx="20"
                        cy="20"
                        r="17"
                        fill="none"
                        stroke="currentColor"
                        strokeWidth="3"
                        strokeLinecap="round"
                        strokeDasharray={circumference}
                        strokeDashoffset={circumference * (1 - percent / 100)}
                        strokeOpacity={percent > 0 ? 1 : 0}
                        className="text-brand-blue"
                    />
                </svg>
                <span
                    aria-hidden="true"
                    className="absolute inset-0 flex items-center justify-center text-sm font-semibold text-brand-blue"
                >
                    {percentage(value)}
                </span>
            </div>
            <span aria-hidden="true" className="text-xs text-ash-600">
                Available capacity
            </span>
        </div>
    );
}

export default function WeeklyCapacityRequests({
    supervisor,
    notice,
    zoneWarning,
    period,
    filters,
    counts,
    requests,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [loading, setLoading] = useState(false);
    const [creating, setCreating] = useState(false);
    const [selectedRequestIds, setSelectedRequestIds] = useState<string[]>([]);
    const [expandedReasons, setExpandedReasons] = useState<string[]>([]);
    const [sliderCapacity, setSliderCapacity] = useState(100);
    const [unavailable, setUnavailable] = useState(false);
    const submitting = useRef(false);
    const form = useForm({
        week_start_date: period.start,
        requested_capacity_percent: '100',
        reason: '',
    });
    const review = useForm({ confirmed: false, request_ids: [] as string[] });
    const reviewPending = useRef(false);
    const cancellation = useForm({ confirmed: true });
    const cancellationPending = useRef(false);
    const [cancelTarget, setCancelTarget] = useState<CapacityRequest | null>(
        null,
    );
    const [target, setTarget] = useState<{
        requests: CapacityRequest[];
        decision: 'approved' | 'rejected';
    } | null>(null);
    const eligibleRequests = supervisor
        ? requests.data.filter((request) =>
              canReviewCapacityRequest(
                  request.status,
                  request.week_start_date,
                  period.start,
              ),
          )
        : [];
    const selectedRequests = eligibleRequests.filter((request) =>
        selectedRequestIds.includes(request.request_id),
    );
    const selectionScope = JSON.stringify([
        filters.status,
        filters.week,
        filters.search,
        requests.current_page,
    ]);
    useEffect(() => setSelectedRequestIds([]), [selectionScope]);
    useEffect(() => setSearch(filters.search), [filters.search]);
    const visit = (
        status: Status,
        query = search,
        week = filters.week ?? 'all',
    ) =>
        router.get(
            supervisor ? supervisorIndex.url() : workerIndex.url(),
            { status, search: query, ...(supervisor ? { week } : {}) },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    const chooseSelected = (decision: 'approved' | 'rejected') => {
        if (selectedRequests.length === 0) return;
        review.reset();
        review.clearErrors();
        setTarget({ requests: selectedRequests, decision });
    };
    return (
        <DirectoryPage
            className={
                supervisor
                    ? 'max-w-full min-w-0 text-brand-blue'
                    : 'capacity-requests-page max-w-full min-w-0 pb-4 text-brand-blue'
            }
        >
            <Head
                title={
                    supervisor
                        ? 'Capacity Requests'
                        : 'Weekly Capacity Requests'
                }
            />
            <div className="flex min-w-0 flex-col items-stretch gap-3 sm:flex-row sm:items-center sm:justify-between">
                <h1 className="min-w-0 text-lg leading-tight font-semibold sm:text-2xl">
                    {supervisor
                        ? 'Capacity Requests'
                        : 'Weekly Capacity Requests'}
                </h1>
                {!supervisor && (
                    <Button
                        className="h-auto min-h-10 w-full min-w-0 px-3 py-2 text-sm whitespace-normal sm:w-auto"
                        onClick={() => {
                            form.reset();
                            form.clearErrors();
                            setSliderCapacity(100);
                            setUnavailable(false);
                            setCreating(true);
                        }}
                    >
                        <Plus className="size-4" aria-hidden="true" />
                        Request Capacity Adjustment
                    </Button>
                )}
            </div>
            {!supervisor && (
                <p className="flex min-w-0 items-start gap-2 text-xs font-medium sm:text-sm">
                    <CalendarDays
                        className="size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span className="min-w-0">
                        Upcoming week: {deliveryWeekRange(period)}
                    </span>
                </p>
            )}
            {zoneWarning && (
                <p
                    role="status"
                    className="rounded-lg border border-ash-200 bg-white p-3 text-sm text-ash-700"
                >
                    {zoneWarning}
                </p>
            )}
            {notice && (
                <p
                    role="status"
                    className="rounded-lg bg-green-50 p-3 text-sm text-green-700"
                >
                    {notice}
                </p>
            )}
            <form
                className="min-w-0 space-y-3 rounded-xl border border-ash-200 bg-white p-3 sm:p-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    visit(filters.status);
                }}
            >
                <Label htmlFor="capacity-request-search">
                    {supervisor
                        ? 'Search Workers or requests'
                        : 'Search requests'}
                </Label>
                <AccountSearchInput
                    id="capacity-request-search"
                    value={search}
                    appliedValue={filters.search}
                    loading={loading}
                    onChange={setSearch}
                    onClear={() => {
                        setSearch('');
                        visit(filters.status, '');
                    }}
                    placeholder={
                        supervisor
                            ? 'Worker name, code or reason'
                            : 'Search by reason'
                    }
                />
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    {supervisor && (
                        <div className="grid gap-2 sm:w-48 sm:shrink-0">
                            <Label htmlFor="capacity-request-week">Week</Label>
                            <select
                                id="capacity-request-week"
                                value={filters.week ?? 'all'}
                                disabled={loading}
                                onChange={(event) =>
                                    visit(
                                        filters.status,
                                        search,
                                        event.currentTarget.value as WeekFilter,
                                    )
                                }
                                className="h-10 w-full rounded-lg border border-ash-200 bg-white px-3 text-sm text-brand-blue shadow-sm focus-visible:outline-2 focus-visible:outline-brand-blue disabled:opacity-50"
                            >
                                <option value="all">All Weeks</option>
                                <option value="previous">Previous Weeks</option>
                                <option value="current">Current Week</option>
                                <option value="upcoming">Upcoming Week</option>
                            </select>
                        </div>
                    )}
                    <div
                        role="group"
                        aria-label="Filter requests by status"
                        className="flex max-w-full flex-wrap gap-2"
                    >
                        {(supervisor
                            ? [...statusFilters, 'cancelled' as const]
                            : statusFilters
                        ).map((status) => (
                            <AccountFilterChip
                                key={status}
                                label={labels[status]}
                                count={counts[status]}
                                selected={filters.status === status}
                                disabled={loading}
                                onClick={() => visit(status)}
                            />
                        ))}
                    </div>
                </div>
            </form>
            {supervisor && eligibleRequests.length > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-ash-200 bg-white p-3">
                    <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                        <Checkbox
                            aria-label="Select all eligible requests on this page"
                            checked={
                                selectedRequests.length ===
                                eligibleRequests.length
                                    ? true
                                    : selectedRequests.length > 0
                                      ? 'indeterminate'
                                      : false
                            }
                            disabled={loading || review.processing}
                            onCheckedChange={(checked) =>
                                setSelectedRequestIds(
                                    checked === true
                                        ? eligibleRequests.map(
                                              (request) => request.request_id,
                                          )
                                        : [],
                                )
                            }
                        />
                        Select all on this page
                        <span className="text-ash-600">
                            {selectedRequests.length} /{' '}
                            {eligibleRequests.length} selected
                        </span>
                    </label>
                    {selectedRequests.length > 0 && (
                        <div className="ml-auto flex flex-wrap justify-end gap-2">
                            <Button
                                className={approvalButton}
                                disabled={loading || review.processing}
                                onClick={() => chooseSelected('approved')}
                            >
                                Approve Selected
                            </Button>
                            <Button
                                variant="destructive"
                                disabled={loading || review.processing}
                                onClick={() => chooseSelected('rejected')}
                            >
                                Reject Selected
                            </Button>
                        </div>
                    )}
                </div>
            )}
            <section
                aria-label="Weekly capacity requests"
                aria-busy={loading}
                className={`application-results grid min-w-0 grid-cols-1 gap-3 ${supervisor ? 'xl:grid-cols-2' : ''}`}
            >
                {requests.data.map((request) => (
                    <article
                        key={request.request_id}
                        className="flex max-w-full min-w-0 flex-col gap-3 rounded-xl border border-ash-200 bg-white p-4 sm:p-5"
                    >
                        <div className="flex items-start justify-between gap-3">
                            <div className="flex min-w-0 items-start gap-3">
                                {supervisor &&
                                    canReviewCapacityRequest(
                                        request.status,
                                        request.week_start_date,
                                        period.start,
                                    ) && (
                                        <label className="flex min-h-11 shrink-0 cursor-pointer items-start pt-1">
                                            <Checkbox
                                                aria-label={`Select request for ${request.worker_name} (${request.employee_code})`}
                                                checked={selectedRequestIds.includes(
                                                    request.request_id,
                                                )}
                                                disabled={
                                                    loading || review.processing
                                                }
                                                onCheckedChange={(checked) =>
                                                    setSelectedRequestIds(
                                                        (current) =>
                                                            checked === true
                                                                ? [
                                                                      ...new Set(
                                                                          [
                                                                              ...current,
                                                                              request.request_id,
                                                                          ],
                                                                      ),
                                                                  ]
                                                                : current.filter(
                                                                      (id) =>
                                                                          id !==
                                                                          request.request_id,
                                                                  ),
                                                    )
                                                }
                                            />
                                        </label>
                                    )}
                                <div className="min-w-0">
                                    <h2 className="font-semibold wrap-break-word">
                                        {request.worker_name}
                                    </h2>
                                    <p className="text-xs text-ash-600">
                                        {request.employee_code}
                                    </p>
                                </div>
                            </div>
                            <span
                                className={`shrink-0 rounded-md px-2 py-1 text-xs font-medium ${request.status === 'approved' ? 'bg-green-50 text-green-700' : request.status === 'rejected' ? 'bg-brand-red-light text-brand-red' : 'bg-ash-100 text-ash-700'}`}
                            >
                                {labels[request.status]}
                            </span>
                        </div>
                        {supervisor ? (
                            <div className="flex min-w-0 flex-wrap items-center gap-3">
                                <div className="flex min-w-0 flex-1 items-center gap-3 rounded-xl bg-brand-blue-light px-3 py-3 text-brand-blue">
                                    <CalendarDays
                                        aria-hidden="true"
                                        className="size-6 shrink-0"
                                    />
                                    <div className="min-w-0 space-y-1">
                                        <p className="text-xs text-ash-600">
                                            Requested week
                                        </p>
                                        <p className="text-sm font-medium">
                                            {deliveryWeekRange(
                                                capacityWeekPeriod(
                                                    request.week_start_date,
                                                ),
                                            ).replace(' - ', ' – ')}
                                        </p>
                                    </div>
                                </div>
                                <CapacityRing
                                    value={request.requested_capacity_percent}
                                />
                            </div>
                        ) : (
                            <div className="flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-2 text-sm text-ash-600">
                                <div className="space-y-1">
                                    {supervisor && (
                                        <p className="text-xs font-medium text-ash-600">
                                            Requested week
                                        </p>
                                    )}
                                    <p className="flex items-center gap-2 font-semibold text-brand-blue">
                                        <CalendarDays
                                            className="size-4 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {deliveryWeekRange(
                                            capacityWeekPeriod(
                                                request.week_start_date,
                                            ),
                                        )}
                                    </p>
                                </div>
                                <div className="ml-auto space-y-1 text-right">
                                    {supervisor && (
                                        <p className="text-xs font-medium text-ash-600">
                                            Available capacity
                                        </p>
                                    )}
                                    <p className="ml-auto font-semibold text-brand-blue">
                                        {percentage(
                                            request.requested_capacity_percent,
                                        )}{' '}
                                        <span className="text-sm font-normal text-ash-600">
                                            capacity
                                        </span>
                                    </p>
                                </div>
                            </div>
                        )}
                        <p className="text-sm text-ash-600">
                            Submitted{' '}
                            {capacityRequestTime(request.requested_at)}
                        </p>
                        {supervisor && (
                            <div className="space-y-1 rounded-lg bg-ash-50 p-3">
                                <p className="text-xs font-medium text-ash-600">
                                    Reason
                                </p>
                                <p className="text-sm wrap-break-word whitespace-pre-wrap">
                                    {request.reason}
                                </p>
                            </div>
                        )}
                        {(request.status === 'approved' ||
                            request.status === 'rejected' ||
                            request.reviewer_name ||
                            request.reviewed_at) && (
                            <dl className="mt-auto space-y-1 border-t border-ash-100 pt-3 text-xs text-ash-600">
                                {(request.status === 'approved' ||
                                    request.status === 'rejected') && (
                                    <div>
                                        <dt className="inline">
                                            Supervisor decision:{' '}
                                        </dt>
                                        <dd className="inline">
                                            {labels[request.status]}
                                        </dd>
                                    </div>
                                )}
                                {request.reviewer_name && (
                                    <div>
                                        <dt className="inline">
                                            Reviewed by:{' '}
                                        </dt>
                                        <dd className="inline">
                                            {request.reviewer_name}
                                        </dd>
                                    </div>
                                )}
                                {request.reviewed_at && (
                                    <div>
                                        <dt className="inline">Reviewed: </dt>
                                        <dd className="inline">
                                            {capacityRequestTime(
                                                request.reviewed_at,
                                            )}
                                        </dd>
                                    </div>
                                )}
                            </dl>
                        )}
                        {!supervisor && (
                            <div className="border-t border-ash-100 pt-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Button
                                        variant="ghost"
                                        className="min-h-10 px-0 text-brand-blue hover:bg-transparent hover:text-brand-blue-hover"
                                        aria-expanded={expandedReasons.includes(
                                            request.request_id,
                                        )}
                                        aria-controls={`capacity-reason-${request.request_id}`}
                                        onClick={() =>
                                            setExpandedReasons((current) =>
                                                current.includes(
                                                    request.request_id,
                                                )
                                                    ? current.filter(
                                                          (id) =>
                                                              id !==
                                                              request.request_id,
                                                      )
                                                    : [
                                                          ...current,
                                                          request.request_id,
                                                      ],
                                            )
                                        }
                                    >
                                        {expandedReasons.includes(
                                            request.request_id,
                                        )
                                            ? 'Hide reason'
                                            : 'View reason'}
                                        <ChevronDown
                                            aria-hidden="true"
                                            className={`size-4 transition-transform ${expandedReasons.includes(request.request_id) ? 'rotate-180' : ''}`}
                                        />
                                    </Button>
                                    {request.status === 'pending' && (
                                        <Button
                                            variant="destructive"
                                            className="ml-auto"
                                            onClick={() => {
                                                cancellation.clearErrors();
                                                setCancelTarget(request);
                                            }}
                                        >
                                            Cancel Request
                                        </Button>
                                    )}
                                </div>
                                {expandedReasons.includes(
                                    request.request_id,
                                ) && (
                                    <p
                                        id={`capacity-reason-${request.request_id}`}
                                        className="pt-3 text-sm wrap-break-word whitespace-pre-wrap"
                                    >
                                        {request.reason}
                                    </p>
                                )}
                            </div>
                        )}
                    </article>
                ))}
            </section>
            {requests.data.length === 0 && (
                <p className="rounded-xl border border-ash-200 bg-white p-6 text-sm text-ash-600">
                    {filters.search || filters.status !== 'all'
                        ? 'No requests match these filters.'
                        : 'No weekly capacity requests yet.'}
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
            <ResponsiveFormPanel
                open={creating}
                onOpenChange={(open) => {
                    if (!form.processing && !submitting.current)
                        setCreating(open);
                }}
                title="Request Capacity Adjustment"
                description={deliveryWeekRange(period)}
                formId="capacity-adjustment"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (form.processing || submitting.current) return;
                    form.transform((data) => ({
                        ...data,
                        week_start_date: period.start,
                        requested_capacity_percent: requestedCapacity(
                            sliderCapacity,
                            unavailable,
                        ),
                    }));
                    submitting.current = true;
                    form.post(store.url(), {
                        preserveScroll: true,
                        onFinish: () => {
                            submitting.current = false;
                        },
                        onSuccess: () => {
                            setCreating(false);
                            form.reset();
                        },
                    });
                }}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="secondary"
                            className="bg-ash-100 text-brand-blue hover:bg-ash-200 dark:hover:bg-ash-200"
                            disabled={form.processing}
                            onClick={() => setCreating(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="bg-brand-blue text-white hover:bg-brand-blue-hover dark:hover:bg-brand-blue-hover"
                        >
                            {form.processing ? 'Submitting…' : 'Submit Request'}
                        </Button>
                    </>
                }
            >
                <div className="flex items-center gap-3 rounded-lg bg-brand-blue-light px-3 py-2 text-brand-blue">
                    <CalendarDays
                        aria-hidden="true"
                        className="size-5 shrink-0"
                    />
                    <div>
                        <p className="text-xs text-ash-600">Upcoming Week</p>
                        <p className="text-sm font-medium">
                            {deliveryWeekRange(period).replace(' - ', ' – ')}
                        </p>
                    </div>
                </div>
                <div className="space-y-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Label htmlFor="capacity-percent">
                            Available capacity
                        </Label>
                        <output
                            htmlFor="capacity-percent"
                            aria-live="polite"
                            className="text-2xl font-semibold tabular-nums"
                        >
                            {unavailable ? 0 : sliderCapacity}%{' '}
                            <span className="text-sm font-normal text-ash-600">
                                available
                            </span>
                        </output>
                    </div>
                    <Slider
                        id="capacity-percent"
                        min="5"
                        max="100"
                        step="5"
                        value={sliderCapacity}
                        disabled={unavailable || form.processing}
                        onChange={(event) =>
                            setSliderCapacity(
                                capacitySliderValue(Number(event.target.value)),
                            )
                        }
                        aria-describedby="capacity-help"
                        aria-invalid={!!form.errors.requested_capacity_percent}
                    />
                    <div
                        className="flex justify-between text-xs text-ash-500"
                        aria-hidden="true"
                    >
                        <span>5%</span>
                        <span>50%</span>
                        <span>100%</span>
                    </div>
                    <p id="capacity-help" className="text-xs text-ash-600">
                        Your available manufacturing capacity for the upcoming
                        week.
                    </p>
                </div>
                <label className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-ash-200 px-3 py-2 text-sm">
                    <Checkbox
                        checked={unavailable}
                        disabled={form.processing}
                        onCheckedChange={(checked) =>
                            setUnavailable(checked === true)
                        }
                    />
                    Unavailable for the entire week
                </label>
                <div className="space-y-2">
                    <Label htmlFor="capacity-reason">Reason</Label>
                    <textarea
                        id="capacity-reason"
                        required
                        disabled={form.processing}
                        maxLength={1000}
                        value={form.data.reason}
                        onChange={(event) =>
                            form.setData('reason', event.target.value)
                        }
                        aria-invalid={!!form.errors.reason}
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
            </ResponsiveFormPanel>
            <AccountPanel
                open={target !== null}
                onOpenChange={(open) => {
                    if (!open && !review.processing && !reviewPending.current)
                        setTarget(null);
                }}
                title={
                    target?.decision === 'approved'
                        ? `Approve Capacity Request${target.requests.length > 1 ? 's' : ''}`
                        : `Reject Capacity Request${target && target.requests.length > 1 ? 's' : ''}`
                }
                description={
                    target
                        ? `${target.requests.length} request${target.requests.length > 1 ? 's' : ''} selected`
                        : ''
                }
                footer={
                    <>
                        <Button
                            variant="secondary"
                            className="bg-ash-100 text-brand-blue hover:bg-ash-200"
                            disabled={review.processing}
                            onClick={() => setTarget(null)}
                        >
                            Cancel
                        </Button>
                        <Button
                            className={
                                target?.decision === 'approved'
                                    ? approvalButton
                                    : undefined
                            }
                            variant={
                                target?.decision === 'rejected'
                                    ? 'destructive'
                                    : 'default'
                            }
                            disabled={
                                !review.data.confirmed || review.processing
                            }
                            onClick={() => {
                                if (
                                    target &&
                                    review.data.confirmed &&
                                    !review.processing &&
                                    !reviewPending.current
                                ) {
                                    reviewPending.current = true;
                                    review.transform((data) => ({
                                        ...data,
                                        request_ids: target.requests.map(
                                            (request) => request.request_id,
                                        ),
                                    }));
                                    review.post(
                                        target.requests.length > 1
                                            ? decideSelected.url({
                                                  decision: target.decision,
                                              })
                                            : decide.url({
                                                  capacityRequest:
                                                      target.requests[0]
                                                          .request_id,
                                                  decision: target.decision,
                                              }),
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => {
                                                setTarget(null);
                                                setSelectedRequestIds([]);
                                            },
                                            onFinish: () => {
                                                reviewPending.current = false;
                                            },
                                        },
                                    );
                                }
                            }}
                        >
                            {target?.decision === 'approved'
                                ? 'Confirm Approval'
                                : 'Confirm Rejection'}
                        </Button>
                    </>
                }
            >
                {target && (
                    <div className="space-y-3">
                        {target.requests.map((request) => (
                            <div
                                key={request.request_id}
                                className="space-y-2 rounded-lg border border-ash-200 bg-ash-50 p-3"
                            >
                                <p className="font-semibold">
                                    {request.worker_name} ·{' '}
                                    {request.employee_code}
                                </p>
                                <p className="text-sm">
                                    <span className="text-ash-600">
                                        Requested week:{' '}
                                    </span>
                                    {deliveryWeekRange(
                                        capacityWeekPeriod(
                                            request.week_start_date,
                                        ),
                                    )}
                                </p>
                                <p>
                                    {percentage(
                                        request.requested_capacity_percent,
                                    )}{' '}
                                    available capacity
                                </p>
                                <p className="text-sm wrap-break-word whitespace-pre-wrap">
                                    <span className="font-medium">
                                        Reason:{' '}
                                    </span>
                                    {request.reason}
                                </p>
                            </div>
                        ))}
                        <label className="flex min-h-11 items-center gap-2 text-sm">
                            <Checkbox
                                checked={review.data.confirmed}
                                onCheckedChange={(value) =>
                                    review.setData('confirmed', value === true)
                                }
                                disabled={review.processing}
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
            <Dialog
                open={cancelTarget !== null}
                onOpenChange={(open) => {
                    if (
                        !open &&
                        !cancellation.processing &&
                        !cancellationPending.current
                    )
                        setCancelTarget(null);
                }}
            >
                <DialogContent className="application-shell max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-2xl border-ash-200 bg-white text-brand-blue sm:max-w-md">
                    <DialogHeader className="pr-6 text-left">
                        <DialogTitle>Cancel Capacity Request?</DialogTitle>
                        <DialogDescription>
                            Cancel this Pending request? It will remain in your
                            history, and you can submit another request for the
                            same week.
                        </DialogDescription>
                    </DialogHeader>
                    {cancelTarget && (
                        <div className="min-w-0 space-y-2 text-sm">
                            <p className="font-medium">
                                {deliveryWeekRange(
                                    capacityWeekPeriod(
                                        cancelTarget.week_start_date,
                                    ),
                                )}
                            </p>
                            <p>
                                {percentage(
                                    cancelTarget.requested_capacity_percent,
                                )}{' '}
                                available capacity
                            </p>
                            <p className="wrap-break-word whitespace-pre-wrap">
                                {cancelTarget.reason}
                            </p>
                        </div>
                    )}
                    {Object.entries(cancellation.errors).map(([key, error]) => (
                        <p
                            key={key}
                            role="alert"
                            className="text-sm text-brand-red"
                        >
                            {error}
                        </p>
                    ))}
                    <DialogFooter className="gap-2">
                        <Button
                            variant="secondary"
                            className="bg-ash-100 text-brand-blue hover:bg-ash-200"
                            disabled={cancellation.processing}
                            onClick={() => setCancelTarget(null)}
                        >
                            Keep Request
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={cancellation.processing}
                            onClick={() => {
                                if (
                                    !cancelTarget ||
                                    cancellation.processing ||
                                    cancellationPending.current
                                )
                                    return;
                                cancellationPending.current = true;
                                cancellation.post(
                                    cancel.url({
                                        capacityRequest:
                                            cancelTarget.request_id,
                                    }),
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => setCancelTarget(null),
                                        onFinish: () => {
                                            cancellationPending.current = false;
                                        },
                                    },
                                );
                            }}
                        >
                            {cancellation.processing
                                ? 'Cancelling…'
                                : 'Confirm Cancellation'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </DirectoryPage>
    );
}

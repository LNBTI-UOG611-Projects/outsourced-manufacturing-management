import { Link } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    accessMessage,
    postAllocation,
    wholeQuantity,
    type AllocationLine,
    type AllocationNetType,
    type AllocationResponse,
} from '@/lib/weekly-stock-allocation';
import { index as weeklyStock } from '@/routes/supervisor/weekly-stock';

type Scope = 'single_type' | 'full_allocation';
type Workflow =
    | 'create_stock'
    | 'use_existing'
    | 'edit_existing'
    | 'review_existing';

type Advice = AllocationResponse & {
    scope: Scope;
    week_start_date: string;
    quantities: Record<string, number>;
    workers: {
        outside_worker_id: string;
        worker_name: string;
        remaining_by_type: Record<string, number>;
        remaining_overall: number | null;
        workflow: Workflow;
    }[];
};

const workflows: Record<Workflow, string> = {
    create_stock: 'Set up a Weekly Stock for this worker first.',
    use_existing: 'Open this worker’s existing empty Planned Stock.',
    edit_existing:
        'Edit this worker’s existing empty Planned Stock to match the requested quantity.',
    review_existing:
        'Review this worker’s existing empty Planned Stock and check the full allocation.',
};

type Props = {
    url: string;
    backUrl: string;
    types: Pick<AllocationNetType, 'net_type_id' | 'type_name'>[];
    fullLines: AllocationLine[] | null;
    maximum: number;
};

export default function StockAllocationAdvice({
    url,
    backUrl,
    types,
    fullLines,
    maximum,
}: Props) {
    const [netType, setNetType] = useState('');
    const [quantity, setQuantity] = useState('');
    const [pending, setPending] = useState(false);
    const [result, setResult] = useState<Advice | null>(null);
    const [message, setMessage] = useState('');
    const busy = useRef(false);
    const whole = wholeQuantity(quantity, maximum);

    async function search(scope: Scope, lines: AllocationLine[]) {
        if (busy.current) return;
        busy.current = true;
        setPending(true);
        setResult(null);
        setMessage('');
        try {
            const { response, data } = await postAllocation<Advice>(url, {
                scope,
                lines,
            });
            if (
                response.ok &&
                data?.scope === scope &&
                Array.isArray(data.workers)
            ) {
                setResult(data);
            } else {
                setMessage(
                    accessMessage(response) ??
                        (response.status === 422 && data?.errors
                            ? Object.values(data.errors).flat().join(' ')
                            : null) ??
                        'Could not check alternatives. Refresh the allocation options and try again.',
                );
            }
        } catch {
            setMessage(
                'Could not connect to check alternatives. Try again when the connection is available.',
            );
        } finally {
            setPending(false);
            busy.current = false;
        }
    }

    return (
        <section
            aria-labelledby="allocation-advice"
            className="space-y-3 rounded-lg border bg-card p-4"
        >
            <h2
                id="allocation-advice"
                className="font-semibold text-brand-blue"
            >
                Alternative workers
            </h2>
            <p className="text-sm text-muted-foreground">
                Check another worker in this zone and week. Capacity is advisory
                and will be checked again when you allocate.
            </p>
            <div className="flex flex-wrap items-end gap-3">
                {types.length > 0 && (
                    <>
                        <div className="grid min-w-44 flex-1 gap-1.5">
                            <Label htmlFor="advice-net-type">
                                Net Type for single-type advice
                            </Label>
                            <select
                                id="advice-net-type"
                                value={netType}
                                onChange={(event) =>
                                    setNetType(event.target.value)
                                }
                                className="h-9 w-full rounded-md border bg-card px-2 text-sm focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <option value="">Select a Net Type</option>
                                {types.map((type) => (
                                    <option
                                        key={type.net_type_id}
                                        value={type.net_type_id}
                                    >
                                        {type.type_name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid w-24 gap-1.5">
                            <Label htmlFor="advice-quantity">Quantity</Label>
                            <Input
                                id="advice-quantity"
                                inputMode="numeric"
                                value={quantity}
                                onChange={(event) =>
                                    setQuantity(event.target.value)
                                }
                            />
                        </div>
                        <Button
                            variant="outline"
                            disabled={pending || !netType || whole === null}
                            onClick={() => {
                                if (whole !== null)
                                    void search('single_type', [
                                        {
                                            net_type_id: netType,
                                            quantity: whole,
                                        },
                                    ]);
                            }}
                        >
                            <Search aria-hidden="true" /> Check one type
                        </Button>
                    </>
                )}
                <Button
                    variant="outline"
                    disabled={pending || fullLines === null}
                    onClick={() => {
                        if (fullLines)
                            void search('full_allocation', fullLines);
                    }}
                >
                    Check full allocation
                </Button>
            </div>
            {!fullLines && (
                <p className="text-xs text-muted-foreground">
                    Enter the full planned quantity across valid, distinct lines
                    to check full-allocation alternatives.
                </p>
            )}
            {pending && (
                <p className="text-sm" role="status">
                    Checking alternative workers…
                </p>
            )}
            {message && (
                <p className="text-sm text-destructive" role="alert">
                    {message}
                </p>
            )}
            {result && (
                <div className="space-y-2" aria-live="polite">
                    <h3 className="text-sm font-semibold">
                        {result.scope === 'single_type'
                            ? 'Single-type advice'
                            : 'Full-allocation alternatives'}
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        {Object.entries(result.quantities)
                            .map(
                                ([id, count]) =>
                                    `${count.toLocaleString()} × ${types.find((type) => type.net_type_id === id)?.type_name ?? 'Net Type'}`,
                            )
                            .join(' · ')}
                    </p>
                    {result.scope === 'single_type' && (
                        <p className="text-sm text-muted-foreground">
                            These results cover only the requested type and
                            quantity.
                        </p>
                    )}
                    {result.workers.length === 0 ? (
                        <p className="text-sm">
                            No eligible alternative workers matched this
                            request.
                        </p>
                    ) : (
                        <ul className="divide-y rounded-md border">
                            {result.workers.map((worker) => (
                                <li
                                    key={worker.outside_worker_id}
                                    className="space-y-1 p-3 text-sm"
                                >
                                    <p className="font-semibold">
                                        {worker.worker_name}
                                    </p>
                                    <p>{workflows[worker.workflow]}</p>
                                    <p className="text-muted-foreground">
                                        {Object.entries(
                                            worker.remaining_by_type,
                                        )
                                            .map(
                                                ([id, capacity]) =>
                                                    `${types.find((type) => type.net_type_id === id)?.type_name ?? 'Net Type'}: ${capacity.toLocaleString()} available`,
                                            )
                                            .join(' · ')}
                                        {worker.remaining_overall !== null &&
                                            ` · ${worker.remaining_overall.toLocaleString()} overall`}
                                    </p>
                                    <Link
                                        className="inline-block font-medium text-brand-blue underline underline-offset-2"
                                        href={weeklyStock({
                                            query: {
                                                outside_worker_id:
                                                    worker.outside_worker_id,
                                                week_start_date:
                                                    result.week_start_date,
                                            },
                                        })}
                                    >
                                        Open worker’s Weekly Stock
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                    <Button asChild variant="ghost" size="sm">
                        <Link href={backUrl}>Return to Weekly Stock</Link>
                    </Button>
                </div>
            )}
        </section>
    );
}

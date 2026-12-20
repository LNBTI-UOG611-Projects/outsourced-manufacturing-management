import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatValue, rateInMinorUnits } from '@/lib/weekly-stock-allocation';
import { rateHistory } from '@/routes/manager/net-types';

type History = {
    data: {
        action: string;
        timestamp: string;
        manager: string | null;
        previous: string | null;
        rate: string;
    }[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

const date = new Intl.DateTimeFormat('en-LK', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Asia/Colombo',
});

export default function RateHistoryDialog({
    id,
    name,
    onClose,
}: {
    id: string;
    name: string;
    onClose: () => void;
}) {
    const [page, setPage] = useState(1);
    const [result, setResult] = useState<{
        page: number;
        data: History | null;
    } | null>(null);
    const history = result?.page === page ? result.data : undefined;

    useEffect(() => {
        const request = new AbortController();
        void (async () => {
            try {
                const response = await fetch(
                    rateHistory.url(id, { query: { page } }),
                    {
                        signal: request.signal,
                        headers: { Accept: 'application/json' },
                    },
                );
                if (!response.ok) throw new Error();
                const data: History = await response.json();
                setResult({ page, data });
            } catch {
                if (!request.signal.aborted) setResult({ page, data: null });
            }
        })();

        return () => request.abort();
    }, [id, page]);

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            <DialogContent
                className="application-shell max-h-[90dvh] overflow-auto rounded-2xl bg-white text-soft-black sm:max-w-lg [&>button]:grid [&>button]:size-10 [&>button]:place-items-center [&>button]:text-brand-blue [&>button]:opacity-100 [&>button:focus-visible]:ring-brand-blue"
                overlayClassName="bg-brand-blue/45 backdrop-blur-sm"
            >
                <DialogHeader>
                    <DialogTitle className="pr-10 text-brand-blue">
                        Rate history
                    </DialogTitle>
                    <DialogDescription>
                        {name} · Times shown in Asia/Colombo.
                    </DialogDescription>
                </DialogHeader>
                <p className="text-sm text-muted-foreground">
                    This history shows recorded revisions. Older rates may be
                    unavailable for catalog entries created before rate
                    recording began.
                </p>
                {history === undefined && (
                    <p role="status">Loading rate history…</p>
                )}
                {history === null && (
                    <p role="alert" className="text-brand-red">
                        Rate history could not be loaded. Close this dialog and
                        try again.
                    </p>
                )}
                {history && (
                    <>
                        {history.data.length === 0 && (
                            <p className="rounded-lg border bg-ash-50 p-3 text-soft-black">
                                No recorded rate revisions.
                            </p>
                        )}
                        <ol className="space-y-2">
                            {history.data.map((entry, index) => (
                                <li
                                    key={entry.timestamp + index}
                                    className="rounded-lg border p-3"
                                >
                                    <p className="font-semibold text-brand-blue">
                                        {entry.previous === null
                                            ? 'Initial rate · '
                                            : formatValue(
                                                  rateInMinorUnits(
                                                      entry.previous,
                                                  ),
                                              ) + ' → '}
                                        {formatValue(
                                            rateInMinorUnits(entry.rate),
                                        )}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {entry.manager ?? 'Manager unavailable'}{' '}
                                        ·{' '}
                                        {date.format(
                                            new Date(
                                                entry.timestamp
                                                    .replace(' ', 'T')
                                                    .replace(
                                                        /([+-]\d\d)$/,
                                                        '$1:00',
                                                    ),
                                            ),
                                        )}
                                    </p>
                                </li>
                            ))}
                        </ol>
                        <div className="flex gap-2">
                            {history.prev_page_url && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setPage(page - 1)}
                                >
                                    Previous
                                </Button>
                            )}
                            {history.next_page_url && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setPage(page + 1)}
                                >
                                    Next
                                </Button>
                            )}
                        </div>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

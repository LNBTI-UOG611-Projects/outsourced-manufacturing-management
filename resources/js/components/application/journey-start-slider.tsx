import { useRef, useState } from 'react';
import { ArrowRight, LockKeyhole } from 'lucide-react';
import { cn } from '@/lib/utils';

export default function JourneyStartSlider({
    ready,
    processing,
    onStart,
}: {
    ready: boolean;
    processing: boolean;
    onStart: () => void;
}) {
    const [progress, setProgress] = useState(0);
    const drag = useRef<{ id: number; x: number } | null>(null);
    const value = useRef(0);
    function release(cancelled = false) {
        const shouldStart =
            !cancelled &&
            drag.current !== null &&
            value.current >= 90 &&
            ready &&
            !processing;
        drag.current = null;
        value.current = 0;
        setProgress(0);
        if (shouldStart) onStart();
    }
    return (
        <div
            className={cn(
                'relative flex h-14 items-center justify-center overflow-hidden rounded-full border',
                ready
                    ? 'border-green-600 bg-green-600 text-white'
                    : 'border-ash-200 bg-ash-200 text-ash-600',
            )}
        >
            <span className="pointer-events-none pl-10 text-sm font-semibold">
                {processing ? 'Starting Journey...' : 'Slide to Start Journey'}
            </span>
            <button
                type="button"
                disabled={!ready || processing}
                aria-label="Drag right to start journey"
                aria-describedby="journey-swipe-help"
                className="absolute inset-y-1 flex w-12 touch-none items-center justify-center rounded-full bg-white text-brand-blue shadow focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-blue disabled:cursor-not-allowed"
                style={{
                    left: `calc(0.25rem + (100% - 3.5rem) * ${progress / 100})`,
                }}
                onPointerDown={(event) => {
                    if (!ready || processing) return;
                    drag.current = { id: event.pointerId, x: event.clientX };
                    event.currentTarget.setPointerCapture(event.pointerId);
                }}
                onPointerMove={(event) => {
                    if (!drag.current || drag.current.id !== event.pointerId)
                        return;
                    const width =
                        event.currentTarget.parentElement!.clientWidth - 56;
                    value.current = Math.min(
                        100,
                        Math.max(
                            0,
                            ((event.clientX - drag.current.x) /
                                Math.max(1, width)) *
                                100,
                        ),
                    );
                    setProgress(value.current);
                }}
                onPointerUp={() => release()}
                onPointerCancel={() => release(true)}
                onLostPointerCapture={() => {
                    if (drag.current) release(true);
                }}
                onKeyDown={(event) => {
                    if (!ready || processing) return;
                    if (event.key === 'ArrowRight') {
                        event.preventDefault();
                        value.current = Math.min(100, value.current + 10);
                        setProgress(value.current);
                    }
                    if (event.key === 'Escape') {
                        value.current = 0;
                        setProgress(0);
                    }
                    if (
                        (event.key === 'Enter' || event.key === ' ') &&
                        value.current >= 90
                    ) {
                        event.preventDefault();
                        value.current = 0;
                        setProgress(0);
                        onStart();
                    }
                }}
            >
                {ready ? (
                    <ArrowRight className="size-5" />
                ) : (
                    <LockKeyhole className="size-5" />
                )}
            </button>
            <span id="journey-swipe-help" className="sr-only">
                Drag the handle at least ninety percent across, then release.
                Keyboard: use Right Arrow, then Enter at the end.
            </span>
        </div>
    );
}

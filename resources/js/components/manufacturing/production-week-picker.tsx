import { CalendarDays, Check, ChevronLeft, ChevronRight } from 'lucide-react';
import { useState, type RefObject } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

const dateFormat = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});
const monthFormat = new Intl.DateTimeFormat('en-GB', {
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
});

function dateKey(date: Date) {
    return date.toISOString().slice(0, 10);
}

function shiftMonth(month: Date, offset: number) {
    const next = new Date(month);
    next.setUTCMonth(next.getUTCMonth() + offset);

    return next;
}

function WeekOptions({
    currentWeek,
    value,
    onSelect,
}: Pick<Props, 'currentWeek' | 'value' | 'onSelect'>) {
    const firstMonth = currentWeek.slice(0, 7);
    const [month, setMonth] = useState(
        () =>
            new Date(
                `${(value >= currentWeek ? value : currentWeek).slice(0, 7)}-01T00:00:00Z`,
            ),
    );
    const monday = new Date(month);
    monday.setUTCDate(1 + ((8 - monday.getUTCDay()) % 7));
    const weeks: string[] = [];

    while (monday.getUTCMonth() === month.getUTCMonth()) {
        const week = dateKey(monday);
        if (week >= currentWeek) weeks.push(week);
        monday.setUTCDate(monday.getUTCDate() + 7);
    }

    return (
        <div className="grid gap-1 rounded-lg border border-ash-200 bg-white p-1">
            <div className="flex items-center justify-between gap-1">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="size-7"
                    aria-label="Previous month"
                    disabled={dateKey(month).slice(0, 7) === firstMonth}
                    onClick={() => setMonth(shiftMonth(month, -1))}
                >
                    <ChevronLeft aria-hidden="true" />
                </Button>
                <span
                    aria-live="polite"
                    className="text-center text-xs font-semibold text-brand-blue"
                >
                    {monthFormat.format(month)}
                </span>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="size-7"
                    aria-label="Next month"
                    disabled={dateKey(month) === '9999-12-01'}
                    onClick={() => setMonth(shiftMonth(month, 1))}
                >
                    <ChevronRight aria-hidden="true" />
                </Button>
            </div>
            {weeks.map((week) => (
                <Button
                    key={week}
                    type="button"
                    variant="ghost"
                    size="sm"
                    aria-pressed={week === value}
                    className={cn(
                        'justify-between px-2',
                        week === value && 'bg-brand-blue-light text-brand-blue',
                    )}
                    onClick={() => onSelect(week)}
                >
                    <span>
                        {dateFormat.format(new Date(`${week}T00:00:00Z`))}
                    </span>
                    {week === value && <Check aria-hidden="true" />}
                </Button>
            ))}
        </div>
    );
}

type Props = {
    id: string;
    className: string;
    currentWeek: string;
    value: string;
    open: boolean;
    disabled: boolean;
    error?: string;
    triggerRef: RefObject<HTMLButtonElement | null>;
    onToggle: () => void;
    onSelect: (week: string) => void;
};

export default function ProductionWeekPicker({
    id,
    className,
    currentWeek,
    value,
    open,
    disabled,
    error,
    triggerRef,
    onToggle,
    onSelect,
}: Props) {
    return (
        <div className="grid min-w-0 gap-2">
            <Label htmlFor={id}>Production week</Label>
            <Button
                id={id}
                ref={triggerRef}
                type="button"
                variant="outline"
                className={cn(className, 'gap-1')}
                disabled={disabled}
                aria-expanded={open}
                aria-controls={`${id}-options`}
                aria-invalid={!!error}
                aria-describedby={error ? `${id}-error` : undefined}
                onClick={onToggle}
            >
                <span className="truncate">
                    {value
                        ? dateFormat.format(new Date(`${value}T00:00:00Z`))
                        : 'Choose a Monday'}
                </span>
                <CalendarDays aria-hidden="true" className="text-ash-500" />
            </Button>
            <div
                id={`${id}-options`}
                role="group"
                aria-label="Production week options"
                hidden={!open}
            >
                {open && (
                    <WeekOptions
                        currentWeek={currentWeek}
                        value={value}
                        onSelect={onSelect}
                    />
                )}
            </div>
            <InputError id={`${id}-error`} role="alert" message={error} />
        </div>
    );
}

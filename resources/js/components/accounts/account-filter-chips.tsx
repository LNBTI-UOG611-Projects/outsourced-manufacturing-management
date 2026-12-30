import type { ReactNode } from 'react';

export type DirectoryCounts = {
    statuses: Record<string, number>;
    roles: Record<string, number>;
    all_roles: number;
};
const chip =
    'inline-flex min-h-9 items-center gap-2 rounded-md border px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-blue disabled:opacity-50';

export function AccountFilterChip({
    label,
    count,
    selected,
    disabled,
    onClick,
    icon,
    className = '',
}: {
    label: string;
    count: number;
    selected: boolean;
    disabled: boolean;
    onClick: () => void;
    icon?: ReactNode;
    className?: string;
}) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            disabled={disabled}
            onClick={onClick}
            className={`${chip} ${selected ? 'border-brand-blue bg-brand-blue text-white' : 'border-ash-200 bg-white text-brand-blue hover:bg-brand-blue-light'} ${className}`}
        >
            {icon}
            {label}
            <span
                className={`rounded px-1.5 text-xs tabular-nums ${selected ? 'bg-white/15' : 'bg-ash-100 text-ash-600'}`}
            >
                {count.toLocaleString('en-US')}
            </span>
        </button>
    );
}

export default function AccountFilterChips({
    counts,
    roles,
    role,
    loading,
    onRole,
}: {
    counts: DirectoryCounts;
    roles: { value: string; label: string }[];
    role: string;
    loading: boolean;
    onRole: (value: string) => void;
}) {
    return (
        <div className="space-y-3 border-t border-ash-200 pt-4">
            <div
                role="group"
                aria-label="Filter accounts by role"
                className="flex flex-wrap gap-2"
            >
                <AccountFilterChip
                    label="All roles"
                    count={counts.all_roles}
                    selected={role === ''}
                    disabled={loading}
                    onClick={() => onRole('')}
                />
                {roles.map((item) => (
                    <AccountFilterChip
                        key={item.value}
                        label={
                            item.value === 'delivery_staff'
                                ? 'Delivery Driver'
                                : item.value === 'outside_worker'
                                  ? 'Outside Worker'
                                  : item.label
                        }
                        count={counts.roles[item.value] ?? 0}
                        selected={role === item.value}
                        disabled={loading}
                        onClick={() => onRole(item.value)}
                    />
                ))}
            </div>
        </div>
    );
}

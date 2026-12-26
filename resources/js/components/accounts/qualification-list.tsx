import { Check, Pencil } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { Qualification } from '@/lib/worker-qualifications';

export default function QualificationList({
    qualifications,
    onEdit,
    busy = false,
    tone = 'neutral',
}: {
    qualifications: Qualification[];
    onEdit?: (qualification: Qualification) => void;
    busy?: boolean;
    tone?: 'neutral' | 'soft';
}) {
    return (
        <ul className="grid gap-2 sm:grid-cols-2">
            {qualifications.map((skill) => (
                <li
                    key={skill.qualification_id}
                    className={`flex min-w-0 items-center gap-3 rounded-lg border p-3 ${tone === 'soft' ? (skill.status === 'qualified' ? 'border-green-100 bg-green-50' : 'border-brand-red/15 bg-brand-red-light') : 'border-ash-200 bg-white'}`}
                >
                    <div className="min-w-0 flex-1">
                        <p
                            title={`${skill.type_name} — ${skill.weekly_capacity}/week`}
                            className="truncate text-sm font-medium text-brand-blue"
                        >
                            {skill.type_name} — {skill.weekly_capacity}
                            /week
                        </p>
                        <span
                            className={`mt-1 inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium ${skill.status === 'qualified' ? 'bg-green-50 text-green-700' : 'bg-brand-red-light text-brand-red'}`}
                        >
                            {skill.status === 'qualified' && (
                                <Check aria-hidden="true" className="size-3" />
                            )}
                            {skill.status === 'qualified'
                                ? 'Qualified'
                                : 'Disqualified'}
                            {skill.net_type_status !== 'active'
                                ? ' · NET type inactive'
                                : ''}
                        </span>
                    </div>
                    {onEdit && (
                        <div className="flex shrink-0 items-center">
                            <Button
                                type="button"
                                size="sm"
                                aria-label={`Edit qualification ${skill.type_name}`}
                                disabled={busy}
                                onClick={() => onEdit(skill)}
                                className="gap-2 bg-brand-blue text-white hover:bg-brand-blue-hover"
                            >
                                <Pencil aria-hidden="true" className="size-4" />
                                Edit
                            </Button>
                        </div>
                    )}
                </li>
            ))}
        </ul>
    );
}

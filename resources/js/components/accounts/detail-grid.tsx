import type { ReactNode } from 'react';

export type DetailField = { label: string; value: ReactNode };

export default function DetailGrid({ fields }: { fields: DetailField[] }) {
    return (
        <dl className="grid grid-cols-1 gap-x-8 gap-y-4 text-sm sm:grid-cols-2">
            {fields.map((field) => (
                <div key={field.label} className="min-w-0 space-y-1">
                    <dt className="text-xs text-ash-500">{field.label}</dt>
                    <dd className="font-medium break-words whitespace-pre-wrap text-soft-black">
                        {field.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

import type { WorkerProfileTab } from '@/lib/worker-profile';

const tabs: { value: WorkerProfileTab; label: string }[] = [
    { value: 'personal', label: 'Personal Information' },
    { value: 'qualifications', label: 'Qualifications & Capacity' },
];

export default function WorkerProfileTabs({
    accountId,
    value,
    onChange,
}: {
    accountId: string;
    value: WorkerProfileTab;
    onChange: (tab: WorkerProfileTab) => void;
}) {
    return (
        <div
            role="tablist"
            aria-label="Worker details sections"
            className="grid grid-cols-2 gap-1 rounded-lg bg-ash-100 p-1 text-left"
        >
            {tabs.map((tab, index) => (
                <button
                    key={tab.value}
                    id={`worker-${accountId}-tab-${tab.value}`}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.value}
                    aria-controls={`worker-${accountId}-panel-${tab.value}`}
                    tabIndex={value === tab.value ? 0 : -1}
                    className={`min-h-11 rounded-md px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-brand-blue ${value === tab.value ? 'bg-brand-blue text-white' : 'text-brand-blue hover:bg-brand-blue-light'}`}
                    onClick={() => onChange(tab.value)}
                    onKeyDown={(event) => {
                        const next =
                            event.key === 'Home'
                                ? 0
                                : event.key === 'End'
                                  ? tabs.length - 1
                                  : event.key === 'ArrowRight'
                                    ? (index + 1) % tabs.length
                                    : event.key === 'ArrowLeft'
                                      ? (index + tabs.length - 1) % tabs.length
                                      : null;
                        if (next === null) return;
                        event.preventDefault();
                        onChange(tabs[next].value);
                        const buttons =
                            event.currentTarget.parentElement?.querySelectorAll<HTMLButtonElement>(
                                '[role="tab"]',
                            );
                        buttons?.[next].focus();
                    }}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

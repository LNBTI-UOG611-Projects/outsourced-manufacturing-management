import { Check } from 'lucide-react';
import {
    sectionKeys,
    sectionNames,
    stageState,
    type NetSections,
    type SectionKey,
} from '@/lib/worker-manufacturing';
import { cn } from '@/lib/utils';

const position: Record<SectionKey, string> = {
    top: 'col-start-2 row-start-1',
    left: 'col-start-1 row-start-2',
    back: 'col-start-2 row-start-2',
    right: 'col-start-3 row-start-2',
    bottom: 'col-start-2 row-start-3',
};
export default function NetSectionDiagram({
    values,
    saved,
    onSelect,
    readOnly,
}: {
    values: NetSections;
    saved: NetSections;
    onSelect: (key: SectionKey) => void;
    readOnly: boolean;
}) {
    return (
        <div
            role="group"
            aria-label="Five manufacturing sections, no front section"
            className="grid grid-cols-3 gap-2"
        >
            {sectionKeys.map((key, index) => {
                const state = stageState(saved, values, key);
                return (
                    <button
                        key={key}
                        type="button"
                        aria-pressed={values[key] === 100}
                        aria-label={`${index + 1}. ${sectionNames[key]}: ${state === 'saved' ? 'Saved' : state === 'selected' ? 'Selected' : 'Not Completed'}`}
                        disabled={readOnly || state === 'saved'}
                        onClick={() => onSelect(key)}
                        className={cn(
                            'relative flex min-h-20 min-w-0 flex-col items-center justify-center gap-1 rounded-xl border p-2 text-center transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-blue',
                            position[key],
                            state === 'selected'
                                ? 'border-brand-blue bg-brand-blue text-white'
                                : state === 'saved'
                                  ? 'border-green-200 bg-green-50 text-green-800 hover:bg-green-100'
                                  : 'border-ash-200 bg-ash-50 text-brand-blue hover:bg-brand-blue-light',
                        )}
                    >
                        <span className="text-[11px] leading-tight font-medium sm:text-xs">
                            {index + 1}. {sectionNames[key]}
                        </span>
                        <span className="text-[10px] font-medium sm:text-xs">
                            {state === 'saved'
                                ? 'Saved'
                                : state === 'selected'
                                  ? 'Selected'
                                  : 'Not Completed'}
                        </span>
                        {values[key] === 100 && (
                            <Check aria-hidden="true" className="size-3" />
                        )}
                    </button>
                );
            })}
        </div>
    );
}

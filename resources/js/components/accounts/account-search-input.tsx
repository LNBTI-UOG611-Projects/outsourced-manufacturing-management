import { Search, X } from 'lucide-react';
import { Input } from '@/components/ui/input';

export default function AccountSearchInput({
    value,
    appliedValue,
    loading,
    onChange,
    onClear,
    automatic = false,
    id = 'account-search',
    placeholder = 'Search accounts',
}: {
    value: string;
    appliedValue: string;
    loading: boolean;
    onChange: (value: string) => void;
    onClear: () => void;
    automatic?: boolean;
    id?: string;
    placeholder?: string;
}) {
    const searchApplied = automatic
        ? value !== ''
        : appliedValue !== '' && value === appliedValue;
    return (
        <div className="flex items-center gap-2" aria-busy={loading}>
            <Input
                id={id}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                maxLength={160}
                placeholder={placeholder}
                className="min-w-0 flex-1 bg-white"
            />
            <button
                type={searchApplied || automatic ? 'button' : 'submit'}
                aria-label={searchApplied ? 'Clear search' : placeholder}
                title={
                    searchApplied
                        ? 'Clear search only'
                        : 'Apply search and filters'
                }
                disabled={loading}
                onClick={searchApplied ? onClear : undefined}
                className="flex size-10 shrink-0 items-center justify-center rounded-md border border-brand-blue bg-white text-brand-blue shadow-sm hover:bg-brand-blue-light focus-visible:outline-2 focus-visible:outline-brand-blue disabled:opacity-50"
            >
                {searchApplied ? (
                    <X aria-hidden="true" className="size-4" />
                ) : (
                    <Search aria-hidden="true" className="size-4" />
                )}
            </button>
        </div>
    );
}

import { useState } from 'react';
import { ChevronDown } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

export default function SearchOptions({
    id,
    value,
    options,
    placeholder,
    onChange,
    floating = false,
}: {
    id: string;
    value: string;
    options: { value: string; label: string }[];
    placeholder: string;
    onChange: (value: string) => void;
    floating?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const results = options.filter((option) =>
        option.label.toLowerCase().includes(search.trim().toLowerCase()),
    );

    return (
        <div
            className="relative space-y-1"
            onBlur={(event) => {
                if (
                    floating &&
                    !event.currentTarget.contains(event.relatedTarget)
                ) {
                    setOpen(false);
                }
            }}
            onKeyDown={(event) => {
                if (event.key === 'Escape' && open) {
                    event.stopPropagation();
                    setOpen(false);
                    document.getElementById(id)?.focus();
                }
            }}
        >
            <Button
                type="button"
                id={id}
                variant="outline"
                className="w-full justify-between font-normal"
                aria-expanded={open}
                aria-controls={id + '-choices'}
                onClick={() => {
                    setSearch('');
                    setOpen(!open);
                }}
            >
                <span className="min-w-0 truncate text-left">
                    {options.find((option) => option.value === value)?.label ??
                        placeholder}
                </span>
                <ChevronDown aria-hidden="true" className="size-4 shrink-0" />
            </Button>
            {open && (
                <div
                    id={id + '-choices'}
                    className={`space-y-1 rounded-md border border-ash-200 bg-ash-50 p-1.5 ${floating ? 'absolute top-full left-0 z-30 mt-1 w-full shadow-lg' : ''}`}
                >
                    <Input
                        aria-label={placeholder + ' search'}
                        placeholder="Search..."
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') event.preventDefault();
                        }}
                    />
                    <div className="account-dialog-scroll max-h-27 overflow-y-auto overscroll-contain">
                        {results.length === 0 && (
                            <p className="px-2 py-1 text-sm text-ash-600">
                                No matches
                            </p>
                        )}
                        {results.map((option) => (
                            <button
                                type="button"
                                key={option.value}
                                aria-pressed={option.value === value}
                                className="block h-9 w-full truncate rounded px-2 text-left text-sm hover:bg-brand-blue-light aria-pressed:bg-brand-blue-light"
                                onClick={() => {
                                    onChange(option.value);
                                    setOpen(false);
                                    document.getElementById(id)?.focus();
                                }}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}

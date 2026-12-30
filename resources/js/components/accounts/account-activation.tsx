export default function AccountActivation({
    name,
    status,
    onChange,
}: {
    name: string;
    status: string;
    onChange?: () => void;
}) {
    const active = status === 'active';
    const content = (
        <>
            <span>{active ? 'Active' : 'Deactivated'}</span>
            {onChange && (
                <span
                    aria-hidden="true"
                    className={`flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors ${active ? 'bg-green-700' : 'bg-brand-red'}`}
                >
                    <span
                        className={`size-5 rounded-full bg-white shadow transition-transform ${active ? 'translate-x-5' : ''}`}
                    />
                </span>
            )}
        </>
    );
    const classes = `flex min-h-11 w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm font-medium ${active ? 'border-green-100 bg-green-50 text-green-700' : 'border-ash-200 bg-ash-100 text-ash-600'}`;
    return onChange ? (
        <button
            type="button"
            role="switch"
            aria-checked={active}
            aria-label={`Account active for ${name}`}
            onClick={onChange}
            className={`${classes} focus-visible:outline-2 focus-visible:outline-brand-blue`}
        >
            {content}
        </button>
    ) : (
        <div className={classes}>{content}</div>
    );
}

export function isStrongPassword(value: string): boolean {
    return (
        value.length >= 12 &&
        /[A-Z]/.test(value) &&
        /[a-z]/.test(value) &&
        /[0-9]/.test(value) &&
        /[^A-Za-z0-9\s]/.test(value)
    );
}

export default function PasswordStrength({ value }: { value: string }) {
    const strong = isStrongPassword(value);
    const score = [
        value.length >= 12,
        /[A-Z]/.test(value),
        /[a-z]/.test(value),
        /[0-9]/.test(value),
        /[^A-Za-z0-9\s]/.test(value),
    ].filter(Boolean).length;
    const level = strong ? 3 : score >= 3 ? 2 : value ? 1 : 0;
    const label =
        level === 3
            ? 'Strong'
            : level === 2
              ? 'Normal'
              : level === 1
                ? 'Weak'
                : 'Password strength';
    const color =
        level === 3
            ? 'bg-green-600'
            : level === 2
              ? 'bg-orange-500'
              : 'bg-brand-red';
    return (
        <div className="space-y-2">
            <div
                role="meter"
                aria-label="Password strength"
                aria-valuemin={0}
                aria-valuemax={3}
                aria-valuenow={level}
                aria-valuetext={label}
                className="flex gap-1.5"
            >
                {[1, 2, 3].map((segment) => (
                    <span
                        key={segment}
                        className={
                            'h-1.5 flex-1 rounded-full ' +
                            (segment <= level ? color : 'bg-ash-200')
                        }
                    />
                ))}
            </div>
            <p aria-live="polite" className="text-xs font-medium text-ash-600">
                {label}
            </p>
            <p className="text-xs text-ash-500">
                At least 12 characters, uppercase and lowercase letters, a
                number and a symbol.
            </p>
        </div>
    );
}

import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

export function Slider({
    className,
    ...props
}: Omit<ComponentProps<'input'>, 'type'>) {
    return (
        <input
            {...props}
            type="range"
            data-slot="slider"
            className={cn(
                'h-11 w-full cursor-pointer accent-brand-blue focus-visible:rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-blue disabled:cursor-not-allowed disabled:opacity-40',
                className,
            )}
        />
    );
}

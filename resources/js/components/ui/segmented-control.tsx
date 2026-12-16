import { cn } from '@/lib/utils';

/**
 * Two to four options in a sunken track; the chosen one is a raised white pill (Day / Week / Map, Field / Office).
 * Text colours are fixed (the app is always light): chosen #1f2a3d, the others #3d4b60.
 */
export function SegmentedControl<T extends string>({
    options,
    value,
    onChange,
    label,
    className,
    itemClassName,
}: {
    options: { value: T; label: string }[];
    value: T;
    onChange: (value: T) => void;
    label: string;
    className?: string;
    /** Extra classes for every option (My Jobs narrows the side padding on a small phone). */
    itemClassName?: string;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            data-slot="segmented-control"
            className={cn('da-track inline-flex gap-1 p-1', className)}
        >
            {options.map((option) => {
                const on = option.value === value;

                return (
                    <button
                        key={option.value}
                        type="button"
                        role="radio"
                        aria-checked={on}
                        data-state={on ? 'on' : 'off'}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'da-press min-h-10 flex-1 rounded-[11px] px-4 text-sm font-semibold whitespace-nowrap',
                            on ? 'da-raised text-[#1f2a3d]' : 'text-[#3d4b60]',
                            itemClassName,
                        )}
                    >
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}

import { cn } from '@/lib/utils';

/** A label with a large switch on the right; the whole row is the button. */
export function SwitchRow({
    checked,
    onChange,
    label,
    testId,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
    testId: string;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            onClick={() => onChange(!checked)}
            data-test={testId}
            className="da-press flex min-h-14 w-full items-center justify-between gap-3 rounded-2xl px-1 text-left text-base font-semibold"
        >
            {label}
            <span
                aria-hidden="true"
                className={cn(
                    'relative h-8 w-14 shrink-0 rounded-full transition-colors',
                    checked ? 'bg-[#1e8cfd]' : 'da-track',
                )}
            >
                <span
                    className={cn(
                        'da-raised absolute top-1 size-6 rounded-full bg-white transition-all',
                        checked ? 'left-7' : 'left-1',
                    )}
                />
            </span>
        </button>
    );
}

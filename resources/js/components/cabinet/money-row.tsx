import { cn } from '@/lib/utils';

/** A label and an amount of a <dl>. */
export function Money({
    label,
    value,
    strong = false,
}: {
    label: string;
    value: string;
    strong?: boolean;
}) {
    return (
        <div className="flex justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'tabular-nums',
                    strong ? 'font-semibold' : 'text-muted-foreground',
                )}
            >
                {value}
            </dd>
        </div>
    );
}

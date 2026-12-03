import { usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** Booking hours: 8 AM … 10 PM (December 3 task). */
const FIRST_HOUR = 8;
const LAST_HOUR = 22;
const MINUTES = ['00', '15', '30', '45'];

const pad = (n: number) => String(n).padStart(2, '0');

/** "HH:MM" plus minutes, kept within the day (23:45 at most). */
export function addMinutesToTime(time: string, minutes: number): string {
    const [h, m] = time.split(':').map(Number);
    const total = Math.min(23 * 60 + 45, (h || 0) * 60 + (m || 0) + minutes);

    return `${pad(Math.floor(total / 60))}:${pad(total % 60)}`;
}

/** The end of a window that starts at `start`: two hours later (December 3 task). */
export const windowEnd = (start: string) => addMinutesToTime(start, 120);

/**
 * A time as two dropdowns, hours (8 AM … 10 PM, in the company's regional format) and minutes (00/15/30/45): no clock
 * dial, no AM/PM buttons and no "Set". A saved time outside them is kept as an extra choice.
 */
export function TimeSelect({
    id,
    value,
    onChange,
    className,
    invalid = false,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    className?: string;
    invalid?: boolean;
}) {
    const t = useTrans();
    const { auth } = usePage().props;
    const locale = auth.company?.locale ?? 'en-US';
    const [hour, minute] = (value || '').split(':');
    const hourNumber = hour === undefined || hour === '' ? null : Number(hour);

    const hours = useMemo(() => {
        const format = new Intl.DateTimeFormat(locale, {
            hour: 'numeric',
            timeZone: 'UTC',
        });
        const list: number[] = [];
        for (let h = FIRST_HOUR; h <= LAST_HOUR; h++) list.push(h);
        if (hourNumber !== null && !list.includes(hourNumber)) {
            list.push(hourNumber);
            list.sort((a, b) => a - b);
        }

        return list.map((h) => ({
            value: pad(h),
            label: format.format(new Date(Date.UTC(2000, 0, 1, h))),
        }));
    }, [locale, hourNumber]);
    const minutes =
        minute && !MINUTES.includes(minute) ? [...MINUTES, minute].sort() : MINUTES;

    return (
        <div className={cn('grid grid-cols-[3fr_2fr] gap-2', className)}>
            <NativeSelect
                id={id}
                value={hour ?? ''}
                aria-label={t('jobs.time_select.hour')}
                aria-invalid={invalid || undefined}
                onChange={(e) =>
                    onChange(`${e.target.value}:${minute || '00'}`)
                }
                data-test={`${id}-hour`}
            >
                {hourNumber === null && <option value="">—</option>}
                {hours.map((h) => (
                    <option key={h.value} value={h.value}>
                        {h.label}
                    </option>
                ))}
            </NativeSelect>
            <NativeSelect
                value={minute ?? '00'}
                aria-label={t('jobs.time_select.minutes')}
                onChange={(e) =>
                    onChange(`${hour || pad(FIRST_HOUR)}:${e.target.value}`)
                }
                data-test={`${id}-minutes`}
            >
                {minutes.map((m) => (
                    <option key={m} value={m}>
                        :{m}
                    </option>
                ))}
            </NativeSelect>
        </div>
    );
}

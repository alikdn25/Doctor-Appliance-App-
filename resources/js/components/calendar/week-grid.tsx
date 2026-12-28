import { Link } from '@inertiajs/react';
import { AlertTriangle, Users } from 'lucide-react';
import type { DragEvent, TouchEvent } from 'react';
import type {
    CalendarVisit,
    Lane,
    UnscheduledJob,
} from '@/components/calendar/types';
import {
    dayLabel,
    inLane,
    jobInLane,
    sideBySide,
} from '@/components/calendar/types';
import { isFinishedJob } from '@/components/jobs/types';
import { useClock } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { useLocale } from '@/lib/locale';
import { isDraftJob, statusLook } from '@/lib/status';
import { cn } from '@/lib/utils';
import { calendar } from '@/routes';

/** Pixels per hour on the week grid. */
export const WEEK_HOUR_PX = 44;

/** A block is never lower than this, so its time can be read. */
const MIN_BLOCK_PX = 22;

type Props = {
    lane: Lane;
    days: string[];
    today: string;
    visits: CalendarVisit[];
    noTime: Record<string, UnscheduledJob[]>;
    noDate: UnscheduledJob[];
    hours: { start: number; end: number };
    /** Minutes since midnight now (the red line on today). */
    nowMinutes: number;
    travelBuffer: number;
    dragging: boolean;
    onVisitDragStart: (
        e: DragEvent,
        visit: CalendarVisit,
        lane: Lane,
        grabOffset: number,
    ) => void;
    onDragEnd: () => void;
    onVisitTouchStart: (
        e: TouchEvent<HTMLElement>,
        visit: CalendarVisit,
        lane: Lane,
        grabOffset: number,
    ) => void;
    onJobDragStart: (e: DragEvent, job: UnscheduledJob) => void;
    onJobTouchStart: (e: TouchEvent<HTMLElement>, job: UnscheduledJob) => void;
    onDrop: (lane: Lane, date: string, minutes: number | null) => void;
    onOpen: (visit: CalendarVisit) => void;
    onOpenJob: (job: UnscheduledJob) => void;
    onOpenDay: (day: string) => void;
    /** A technician who may book: an empty place opens Book customer on that day and time. */
    onEmptySlot?: (day: string, minutes: number) => void;
};

/**
 * One person's week (December 23 task), the same on a phone and a computer: seven days across (all of them on a
 * 360 px screen), hours down. A job is a coloured block as tall as its time; jobs at the same time stand side by
 * side; jobs without a time are thin bars above the hours of their day. Today is marked, with the current time on
 * it. A tap on a day opens Day, a block is dragged to another day and time.
 */
export function WeekGrid({
    lane,
    days,
    today,
    visits,
    noTime,
    noDate,
    hours,
    nowMinutes,
    travelBuffer,
    dragging,
    onVisitDragStart,
    onDragEnd,
    onVisitTouchStart,
    onJobDragStart,
    onJobTouchStart,
    onDrop,
    onOpen,
    onOpenJob,
    onOpenDay,
    onEmptySlot,
}: Props) {
    const t = useTrans();
    const clock = useClock();
    const locale = useLocale();
    const height = (hours.end - hours.start) * WEEK_HOUR_PX;
    const y = (minutes: number) =>
        ((minutes - hours.start * 60) / 60) * WEEK_HOUR_PX;
    const hourList = Array.from(
        { length: hours.end - hours.start },
        (_, i) => hours.start + i,
    );
    const hourParts = (h: number) => {
        const parts = new Intl.DateTimeFormat(locale, {
            hour: 'numeric',
            timeZone: 'UTC',
        }).formatToParts(new Date(Date.UTC(2000, 0, 1, h)));

        return {
            hour: parts.find((p) => p.type === 'hour')?.value ?? String(h),
            period: (
                parts.find((p) => p.type === 'dayPeriod')?.value ?? ''
            ).replace(/[.\s]/g, ''),
        };
    };
    const untimed = days.map((day) => [
        ...(day === today ? noDate.filter((job) => jobInLane(job, lane)) : []),
        ...(noTime[day] ?? []).filter((job) => jobInLane(job, lane)),
    ]);
    const columns =
        'grid grid-cols-[1.625rem_repeat(7,minmax(0,1fr))] sm:grid-cols-[3rem_repeat(7,minmax(0,1fr))]';

    return (
        <div className="da-card overflow-hidden" data-test="week-grid">
            <div className={cn(columns, 'border-b')}>
                <span />
                {days.map((day) => (
                    <Link
                        key={day}
                        href={calendar({ query: { view: 'day', date: day } })}
                        aria-label={dayLabel(day, locale)}
                        aria-current={day === today ? 'date' : undefined}
                        data-test="week-day"
                        className={cn(
                            'flex min-h-11 min-w-0 flex-col items-center justify-center border-l py-1',
                            day === today && 'bg-primary/10',
                        )}
                    >
                        <span className="text-[10px] leading-3 font-medium text-muted-foreground sm:text-xs">
                            {dayLabel(day, locale, { weekday: 'short' })}
                        </span>
                        <span
                            className={cn(
                                'mt-0.5 flex size-6 items-center justify-center rounded-full text-sm font-semibold tabular-nums',
                                day === today &&
                                    'bg-primary text-primary-foreground shadow-sm',
                            )}
                        >
                            {Number(day.slice(8))}
                        </span>
                    </Link>
                ))}
            </div>

            {untimed.some((jobs) => jobs.length > 0) && (
                <div
                    className={cn(columns, 'border-b bg-amber-50/60')}
                    data-test="no-time-strip"
                >
                    <span className="self-center text-center text-[8px] leading-[9px] font-medium text-muted-foreground sm:text-[10px]">
                        {t('calendar.no_time')}
                    </span>
                    {untimed.map((jobs, index) => (
                        <ul
                            key={days[index]}
                            className="min-w-0 space-y-0.5 border-l p-px py-0.5"
                            data-day={days[index]}
                        >
                            {jobs.map((job) => (
                                <li key={job.id}>
                                    <button
                                        type="button"
                                        draggable
                                        onDragStart={(e) =>
                                            onJobDragStart(e, job)
                                        }
                                        onDragEnd={onDragEnd}
                                        onTouchStart={(e) =>
                                            onJobTouchStart(e, job)
                                        }
                                        onContextMenu={(e) =>
                                            e.preventDefault()
                                        }
                                        onClick={() => onOpenJob(job)}
                                        title={`#${job.number} ${job.customer ?? ''}`}
                                        className="block h-[18px] w-full cursor-grab overflow-hidden rounded border border-amber-300 bg-amber-100 px-0.5 text-left text-[9px] leading-4 font-semibold whitespace-nowrap text-amber-950 shadow-sm select-none [-webkit-touch-callout:none] sm:text-[11px]"
                                        data-test="no-time-job"
                                    >
                                        {job.customer ?? `#${job.number}`}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    ))}
                </div>
            )}

            <div className={cn(columns, 'relative')}>
                <div className="relative" style={{ height }}>
                    {hourList.map((h) => {
                        const { hour, period } = hourParts(h);

                        return (
                            <span
                                key={h}
                                className={cn(
                                    'absolute right-0.5 text-right text-[10px] leading-[10px] text-muted-foreground tabular-nums sm:right-1 sm:text-[11px]',
                                    h === hours.start
                                        ? 'translate-y-0.5'
                                        : '-translate-y-1',
                                )}
                                style={{ top: y(h * 60) }}
                            >
                                {hour}
                                {period && (
                                    <span className="block text-[8px] leading-[9px] sm:ml-0.5 sm:inline sm:text-[11px]">
                                        {period}
                                    </span>
                                )}
                            </span>
                        );
                    })}
                </div>
                {days.map((day) => {
                    const placed = sideBySide(
                        visits.filter((v) => v.date === day && inLane(v, lane)),
                        (MIN_BLOCK_PX / WEEK_HOUR_PX) * 60,
                    );

                    return (
                        <div
                            key={day}
                            className={cn(
                                'relative min-w-0 border-l',
                                day === today && 'bg-primary/5',
                                dragging && 'bg-muted/40',
                            )}
                            style={{ height }}
                            data-drop-lane={lane.id ?? ''}
                            data-drop-date={day}
                            data-drop-mode="time"
                            data-hour-start={hours.start}
                            data-hour-px={WEEK_HOUR_PX}
                            data-test="week-column"
                            onDragOver={(e) => e.preventDefault()}
                            onDrop={(e) => {
                                e.preventDefault();
                                const rect =
                                    e.currentTarget.getBoundingClientRect();
                                onDrop(
                                    lane,
                                    day,
                                    hours.start * 60 +
                                        ((e.clientY - rect.top) /
                                            WEEK_HOUR_PX) *
                                            60,
                                );
                            }}
                            onClick={(e) => {
                                if (e.target !== e.currentTarget || dragging)
                                    return;
                                if (!onEmptySlot) return onOpenDay(day);
                                const rect =
                                    e.currentTarget.getBoundingClientRect();
                                onEmptySlot(
                                    day,
                                    hours.start * 60 +
                                        ((e.clientY - rect.top) /
                                            WEEK_HOUR_PX) *
                                            60,
                                );
                            }}
                        >
                            {hourList.map((h) => (
                                <div
                                    key={h}
                                    className="pointer-events-none absolute inset-x-0 border-t border-dashed border-border/70"
                                    style={{ top: y(h * 60) }}
                                />
                            ))}
                            {day === today &&
                                nowMinutes >= hours.start * 60 &&
                                nowMinutes <= hours.end * 60 && (
                                    <div
                                        data-test="now-line"
                                        className="pointer-events-none absolute inset-x-0 z-10 border-t-2 border-[var(--now-line)] before:absolute before:-top-[5px] before:-left-1 before:size-2 before:rounded-full before:bg-[var(--now-line)]"
                                        style={{ top: y(nowMinutes) }}
                                    />
                                )}
                            {placed.map(({ visit, column, count }) => {
                                const tone = statusLook(visit.job.status).tone;
                                const px = Math.max(
                                    ((visit.end_minutes - visit.start_minutes) /
                                        60) *
                                        WEEK_HOUR_PX,
                                    MIN_BLOCK_PX,
                                );
                                const together = visit.together
                                    ? t('jobs.together', {
                                          names: visit.together.join(', '),
                                      })
                                    : null;
                                const grab = (
                                    clientY: number,
                                    element: HTMLElement,
                                ) =>
                                    ((clientY -
                                        element.getBoundingClientRect().top) /
                                        WEEK_HOUR_PX) *
                                    60;

                                return (
                                    <button
                                        key={visit.id}
                                        type="button"
                                        draggable={visit.movable}
                                        onDragStart={(e) =>
                                            onVisitDragStart(
                                                e,
                                                visit,
                                                lane,
                                                grab(
                                                    e.clientY,
                                                    e.currentTarget,
                                                ),
                                            )
                                        }
                                        onDragEnd={onDragEnd}
                                        onTouchStart={(e) =>
                                            onVisitTouchStart(
                                                e,
                                                visit,
                                                lane,
                                                grab(
                                                    e.touches[0].clientY,
                                                    e.currentTarget,
                                                ),
                                            )
                                        }
                                        onContextMenu={(e) =>
                                            e.preventDefault()
                                        }
                                        onClick={() => onOpen(visit)}
                                        aria-label={[
                                            dayLabel(day, locale),
                                            clock.range(
                                                visit.start_time,
                                                visit.end_time,
                                            ),
                                            visit.job.customer,
                                            visit.job.status_label,
                                            together,
                                            visit.conflict
                                                ? t('calendar.conflict', {
                                                      minutes: travelBuffer,
                                                  })
                                                : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                        data-test="week-visit"
                                        data-visit={visit.id}
                                        data-status={visit.job.status}
                                        className={cn(
                                            'absolute overflow-hidden rounded-md border border-l-[3px] px-0.5 py-px text-left text-[9px] leading-[11px] text-[#1f2a3d] shadow-[inset_0_1px_0_rgba(255,255,255,.7),0_2px_4px_-1px_rgba(15,23,42,.3)] select-none [-webkit-touch-callout:none] sm:px-1 sm:text-[11px] sm:leading-[14px]',
                                            visit.movable && 'cursor-grab',
                                            isDraftJob(visit.job.status) &&
                                                'border-dashed',
                                            visit.conflict &&
                                                'border-danger ring-1 ring-danger',
                                            isFinishedJob(visit.job.status) &&
                                                'grayscale',
                                        )}
                                        style={{
                                            top: y(visit.start_minutes),
                                            height: px - 1,
                                            left: `calc(${(column * 100) / count}% + 1px)`,
                                            width: `calc(${100 / count}% - 2px)`,
                                            background: `linear-gradient(135deg, var(--status-${tone}-from), var(--status-${tone}-to))`,
                                            borderLeftColor: `var(--status-${tone}-text)`,
                                        }}
                                    >
                                        <span className="flex items-center gap-px font-bold tabular-nums">
                                            {visit.conflict && (
                                                <AlertTriangle className="size-2.5 shrink-0 text-red-700" />
                                            )}
                                            {visit.together && (
                                                <Users
                                                    className="size-2.5 shrink-0 text-violet-800"
                                                    data-test="week-together"
                                                />
                                            )}
                                            <span className="truncate">
                                                {clock
                                                    .clock(visit.start_time)
                                                    .replace(
                                                        /\s?[ap]\.?m\.?/i,
                                                        '',
                                                    )}
                                            </span>
                                        </span>
                                        <span className="block font-medium [overflow-wrap:anywhere]">
                                            {visit.job.customer ??
                                                `#${visit.job.number}`}
                                        </span>
                                        {together && (
                                            <span className="block [overflow-wrap:anywhere] text-violet-900">
                                                {together}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

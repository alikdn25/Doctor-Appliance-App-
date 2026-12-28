import { Head, Link, router, usePage } from '@inertiajs/react';
import { NewMessagesBadge } from '@/components/jobs/new-messages-badge';
import { NoAddressBadge } from '@/components/jobs/no-address-badge';
import {
    AlertTriangle,
    ChevronDown,
    MapPin,
    Navigation,
    Pencil,
    SlidersHorizontal,
    Mic,
} from 'lucide-react';
import type { DragEvent, TouchEvent } from 'react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { DayMap } from '@/components/calendar/day-map';
import { NoTimeStrip } from '@/components/calendar/no-time-strip';
import type { Paginated } from '@/components/pagination-links';
import { filterQuery, JobFilters } from '@/components/jobs/job-filters';
import type { JobFilterState } from '@/components/jobs/job-filters';
import { JobSearchResults } from '@/components/jobs/job-search-results';
import type { JobRow } from '@/components/jobs/types';
import { SearchField } from '@/components/ui/search-field';
import { DayGrid, HOUR_PX } from '@/components/calendar/day-grid';
import type {
    CalendarVisit,
    DragItem,
    Lane,
    UnscheduledJob,
} from '@/components/calendar/types';
import {
    dayLabel,
    dayOrder,
    inLane,
    jobInLane,
    routeUrl,
    toTime,
} from '@/components/calendar/types';
import {
    PersonChips,
    useCalendarPerson,
} from '@/components/calendar/person-chips';
import { ContactLines, TogetherLine } from '@/components/jobs/contact-lines';
import { WeekGrid } from '@/components/calendar/week-grid';
import { StatusBadge } from '@/components/jobs/status-badge';
import { TechnicianPicker } from '@/components/jobs/technician-picker';
import type { Assignable } from '@/components/jobs/types';
import { isFinishedJob } from '@/components/jobs/types';
import { VisitDialog } from '@/components/jobs/visit-dialog';
import { headerButtonClass, ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { DayNav } from '@/components/ui/day-nav';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { SegmentedControl } from '@/components/ui/segmented-control';
import { StickyActionBar } from '@/components/ui/sticky-action-bar';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTouchDrag } from '@/hooks/use-touch-drag';
import { useClock } from '@/lib/datetime';
import { TaskList } from '@/components/tasks/task-list';
import { TaskSheet } from '@/components/tasks/task-sheet';
import type { TaskItem } from '@/components/tasks/types';
import { useDaySwipe } from '@/hooks/use-day-swipe';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { useLocale } from '@/lib/locale';
import { calendar } from '@/routes';
import { create as bookCustomer, show as showJob } from '@/routes/jobs';
import {
    move,
    store as storeVisit,
    transfer as transferVisits,
} from '@/routes/visits';

type Props = {
    /** The same search as Jobs: any job, deleted ones marked. */
    search?: string;
    jobFilters: JobFilterState;
    searchResults?: {
        data: JobRow[];
        total: number;
        links: Paginated<JobRow>['links'];
    } | null;
    view: 'day' | 'week' | 'map';
    date: string;
    today: string;
    days: string[];
    previous: string;
    next: string;
    hours: { start: number; end: number };
    travelBuffer: number;
    lanes: Lane[];
    visits: CalendarVisit[];
    unscheduled: UnscheduledJob[];
    /** Jobs with a day but no time, by day (a strip above the hours). */
    noTime?: Record<string, UnscheduledJob[]>;
    /** Jobs with no day and no time (above today). */
    noDate?: UnscheduledJob[];
    assignableUsers: Assignable[];
    nowMinutes?: number;
    tasks?: TaskItem[];
    /** Owner and office: everyone's schedule and moving jobs; a technician sees only their own. */
    canDispatch?: boolean;
    canBook?: boolean;
};

/** New visits dropped on the calendar get a 2-hour arrival window and a 1-hour estimate. */
const NEW_WINDOW = 120;
const snap = (minutes: number) => Math.round(minutes / 15) * 15;

export default function CalendarPage({
    search = '',
    jobFilters,
    searchResults = null,
    view,
    date,
    today,
    days,
    previous,
    next,
    hours,
    travelBuffer,
    lanes,
    visits: allVisits,
    unscheduled,
    noTime = {},
    noDate = [],
    assignableUsers,
    nowMinutes = 0,
    tasks = [],
    canDispatch = true,
    canBook = canDispatch,
}: Props) {
    const t = useTrans();
    const [editingTask, setEditingTask] = useState<TaskItem | null>(null);
    // Solo: every job is the Owner's, so there is nobody to transfer to.
    const worksAlone = usePage().props.auth.company?.works_alone ?? false;
    // Finished work is hidden by default; "Show completed" brings it back (greyed out). Remembered per device.
    const [showCompleted, setShowCompleted] = useState(() => {
        try {
            return localStorage.getItem('calendar.showCompleted') === '1';
        } catch {
            return false;
        }
    });
    const toggleCompleted = (on: boolean) => {
        setShowCompleted(on);

        try {
            localStorage.setItem('calendar.showCompleted', on ? '1' : '0');
        } catch {
            // Storage unavailable (private mode): the choice lasts for this page only.
        }
    };
    const find = (text: string, chosen: Record<string, string>) =>
        router.get(
            calendar().url,
            { view, date, ...(text ? { search: text } : {}), ...chosen },
            { preserveScroll: true, preserveState: true },
        );
    const [filtersOpen, setFiltersOpen] = useState(false);
    // All / Me / one person, over Day, Week and Map (December 23 task).
    const {
        person,
        lane: personLane,
        choose: choosePerson,
    } = useCalendarPerson(lanes);
    // The drag hint is shown once, until "Got it".
    const [hintSeen, setHintSeen] = useState(() => {
        try {
            return localStorage.getItem('calendar.hintSeen') === '1';
        } catch {
            return false;
        }
    });
    const dismissHint = () => {
        setHintSeen(true);
        try {
            localStorage.setItem('calendar.hintSeen', '1');
        } catch {
            // Storage unavailable: hidden for this page only.
        }
    };
    const visits = showCompleted
        ? allVisits
        : allVisits.filter((visit) => !isFinishedJob(visit.job.status));
    const hiddenCount = allVisits.length - visits.length;
    // Jobs of a person in the shown days: the booked ones and those without a time.
    const untimedOf = (lane: Lane) =>
        [...noDate, ...Object.values(noTime).flat()].filter((job) =>
            jobInLane(job, lane),
        ).length;
    const jobsOf = (lane: Lane) =>
        visits.filter((visit) => inLane(visit, lane)).length + untimedOf(lane);
    const countLabel = (lane: Lane) => {
        const count = jobsOf(lane);

        return count === 0
            ? t('calendar.no_jobs')
            : t(count === 1 ? 'calendar.job_count_one' : 'calendar.job_count', {
                  count,
              });
    };
    // "All": a schedule for each person who has a job or a task here; Unassigned only with jobs in it. With nothing at
    // all the first person's empty one stays, to book into.
    const busyLanes = lanes.filter(
        (lane) =>
            jobsOf(lane) > 0 ||
            (lane.id !== null &&
                tasks.some((task) => task.user_id === lane.id)),
    );
    const shownLanes = personLane
        ? [personLane]
        : busyLanes.length > 0
          ? busyLanes
          : lanes.slice(0, 1);
    const personVisits = personLane
        ? visits.filter((visit) => inLane(visit, personLane))
        : visits;
    const laneJobs = (jobs: UnscheduledJob[], lane: Lane) =>
        jobs.filter((job) => jobInLane(job, lane));
    const clock = useClock();
    const locale = useLocale();
    const drag = useRef<DragItem | null>(null);
    const [dragging, setDragging] = useState(false);
    const [details, setDetails] = useState<CalendarVisit | null>(null);
    const [editing, setEditing] = useState<CalendarVisit | null>(null);
    const [scheduling, setScheduling] = useState<UnscheduledJob | null>(null);
    // "Transfer" (owner's fixes, October 19): tick jobs of one person's lane, then "Move to…" another person.
    const [transferLane, setTransferLane] = useState<number | null | undefined>(
        undefined,
    );
    const [selected, setSelected] = useState<number[]>([]);
    const [moveOpen, setMoveOpen] = useState(false);
    const stopTransfer = () => {
        setTransferLane(undefined);
        setSelected([]);
        setMoveOpen(false);
    };
    const moveSelected = (userId: number | null) => {
        if (userId === null) return;
        setMoveOpen(false);
        router.post(
            transferVisits().url,
            {
                visit_ids: selected,
                from_user_id: transferLane ?? null,
                to_user_id: userId,
            },
            {
                ...options,
                // What is left in the lane can be ticked and given to someone else.
                onSuccess: () => setSelected([]),
            },
        );
    };
    const oneSelected =
        selected.length === 1
            ? visits.find((v) => v.id === selected[0])
            : undefined;

    const go = (query: Record<string, string>) =>
        router.get(
            calendar().url,
            { view, date, ...query },
            {
                preserveScroll: true,
            },
        );

    // Swipe left / right on the schedule: the next / previous day (week: week) at once (December 3 task).
    const daySwipe = useDaySwipe((step) =>
        go({ date: step === 1 ? next : previous }),
    );

    const options = {
        preserveScroll: true,
        preserveState: true,
        onError: (errors: Record<string, string>) =>
            toast.error(Object.values(errors)[0]),
    };

    const startDrag = (e: DragEvent, item: DragItem) => {
        drag.current = item;
        setDragging(true);
        e.dataTransfer.effectAllowed = 'move';
        // Firefox needs data to start a drag.
        e.dataTransfer.setData('text/plain', String(item.kind));
    };

    const endDrag = () => {
        setDragging(false);
    };

    const drop = (lane: Lane, day: string, minutes: number | null) => {
        const item = drag.current;
        drag.current = null;
        setDragging(false);

        if (!item) {
            return;
        }

        if (item.kind === 'visit') {
            const { visit } = item;
            const start =
                minutes === null
                    ? visit.start_minutes
                    : snap(minutes - item.grabOffset);

            if (
                day === visit.date &&
                start === visit.start_minutes &&
                lane.id === item.fromLane
            ) {
                return;
            }

            router.put(
                move(visit.id).url,
                {
                    date: day,
                    start_time: toTime(start),
                    from_user_id: item.fromLane,
                    to_user_id: lane.id,
                },
                options,
            );

            return;
        }

        const start = Math.min(
            minutes === null ? hours.start * 60 : snap(minutes),
            24 * 60 - NEW_WINDOW,
        );

        router.post(
            storeVisit(item.job.id).url,
            {
                date: day,
                start_time: toTime(start),
                end_time: toTime(start + NEW_WINDOW),
                estimated_duration_minutes: 60,
                assignee_ids: lane.id === null ? [] : [lane.id],
                back: true,
            },
            options,
        );
    };

    // Phones: press and hold, then drag with the finger.
    const touch = useTouchDrag<DragItem>({
        hourPx: HOUR_PX,
        onStart: (item) => {
            drag.current = item;
            setDragging(true);
        },
        onDrop: (item, target) => {
            drag.current = item;
            drop(
                { id: target.lane, name: null, inactive: false },
                target.date,
                target.minutes,
            );
        },
        onCancel: () => {
            drag.current = null;
            setDragging(false);
        },
    });

    const touchVisit = (
        e: TouchEvent<HTMLElement>,
        visit: CalendarVisit,
        lane: Lane,
        grabOffset: number,
    ) => {
        if (visit.movable) {
            touch.begin(
                e,
                { kind: 'visit', visit, fromLane: lane.id, grabOffset },
                `${clock.clock(visit.start_time)} ${visit.job.customer ?? ''}`,
            );
        }
    };

    const open = (visit: CalendarVisit) => {
        if (!touch.consumeClick()) {
            setDetails(visit);
        }
    };

    const dragVisit = (
        e: DragEvent,
        visit: CalendarVisit,
        lane: Lane,
        grabOffset: number,
    ) => startDrag(e, { kind: 'visit', visit, fromLane: lane.id, grabOffset });

    const dragJob = (e: DragEvent, job: UnscheduledJob) =>
        canDispatch ? startDrag(e, { kind: 'job', job }) : e.preventDefault();
    const touchJob = (e: TouchEvent<HTMLElement>, job: UnscheduledJob) =>
        canDispatch &&
        touch.begin(
            e,
            { kind: 'job', job },
            `#${job.number} ${job.customer ?? ''}`,
        );
    const openJob = (job: UnscheduledJob) =>
        !touch.consumeClick() && router.visit(showJob(job.id).url);
    const bookSlot = (lane: Lane, minutes: number, day = date) =>
        router.visit(
            bookCustomer({
                query: {
                    book: 1,
                    date: day,
                    start: toTime(Math.floor(minutes / 30) * 30),
                    ...(lane.id !== null ? { technician: lane.id } : {}),
                },
            }).url,
        );

    const title =
        view !== 'week'
            ? dayLabel(date, locale, {
                  weekday: 'long',
                  month: 'long',
                  day: 'numeric',
                  year: 'numeric',
              })
            : t('calendar.week_of', {
                  date: dayLabel(days[0], locale, {
                      month: 'long',
                      day: 'numeric',
                      year: 'numeric',
                  }),
              });

    const people = shownLanes.filter((lane) => lane.id !== null);

    const toSchedule = (
        <>
            <p className="mb-2 text-xs text-muted-foreground">
                {t('calendar.to_schedule_hint')}
            </p>
            {unscheduled.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('calendar.nothing_to_schedule')}
                </p>
            ) : (
                <ul className="max-h-96 space-y-2 overflow-y-auto">
                    {unscheduled.map((job) => (
                        <li key={job.id}>
                            <button
                                type="button"
                                draggable
                                onDragStart={(e) =>
                                    startDrag(e, {
                                        kind: 'job',
                                        job,
                                    })
                                }
                                onDragEnd={endDrag}
                                onTouchStart={(e) =>
                                    touch.begin(
                                        e,
                                        { kind: 'job', job },
                                        `#${job.number} ${job.customer ?? ''}`,
                                    )
                                }
                                onContextMenu={(e) => e.preventDefault()}
                                onClick={() =>
                                    !touch.consumeClick() && setScheduling(job)
                                }
                                className="block w-full cursor-grab rounded-md border bg-card p-2 text-left text-xs shadow-sm select-none [-webkit-touch-callout:none] hover:bg-muted/50"
                            >
                                <span className="flex items-center justify-between gap-2">
                                    <span className="font-medium">
                                        #{job.number} {job.customer}
                                    </span>
                                    <StatusBadge
                                        status={job.status}
                                        label={job.status_label}
                                    />
                                </span>
                                <span className="block truncate text-muted-foreground">
                                    {[
                                        job.job_type_label,
                                        job.appliances.join(', '),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                                <span className="block truncate text-muted-foreground">
                                    {job.address || <NoAddressBadge />}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );

    const below = view === 'week' && 'max-md:order-last';

    return (
        <>
            <Head title={t('calendar.title')} />

            <ScreenHeader
                title={t('calendar.title')}
                subtitle={title}
                actions={
                    <button
                        type="button"
                        className={headerButtonClass}
                        aria-label={t('calendar.filters')}
                        onClick={() => setFiltersOpen(true)}
                        data-test="calendar-filters"
                    >
                        <SlidersHorizontal className="size-5" />
                    </button>
                }
            />

            {/* Week on a phone: the grid comes right under the names, the rest below it, so the whole week shows. */}
            <div className="flex flex-col gap-3 p-4">
                {/* Day | Week | Map, then ‹ day ›, Today and a separate calendar icon to pick a date. */}
                <div className="flex flex-wrap items-center gap-2">
                    <SegmentedControl
                        label={t('calendar.title')}
                        value={view}
                        onChange={(v) =>
                            router.get(
                                calendar().url,
                                { view: v, date },
                                { preserveScroll: true },
                            )
                        }
                        options={(['day', 'week', 'map'] as const).map((v) => ({
                            value: v,
                            label: t(`calendar.${v}`),
                        }))}
                    />
                    <DayNav
                        date={date}
                        label={
                            days.includes(today) && view !== 'week'
                                ? t('calendar.today')
                                : dayLabel(date, locale)
                        }
                        isToday={days.includes(today)}
                        onPrevious={() => go({ date: previous })}
                        onNext={() => go({ date: next })}
                        onToday={() => go({ date: today })}
                        onPick={(picked) => go({ date: picked })}
                        labels={{
                            previous: t('calendar.previous'),
                            next: t('calendar.next'),
                            today: t('calendar.today'),
                            pick: t('jobs.visit_fields.date'),
                        }}
                        labelTestId="calendar-date"
                    />
                </div>

                {!hintSeen && canDispatch && view !== 'map' && (
                    <div
                        className={cn(
                            'da-card flex items-center gap-3 p-3 text-sm',
                            below,
                        )}
                        data-test="calendar-hint"
                    >
                        <p className="min-w-0 flex-1 text-muted-foreground">
                            {t('calendar.drag_hint')}
                        </p>
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={dismissHint}
                        >
                            {t('calendar.got_it')}
                        </Button>
                    </div>
                )}

                {canDispatch && (
                    <div className={cn('space-y-3', below)}>
                        {/* Phones: the jobs to schedule fold above the grid (§9.2); on wide screens they are a column. */}
                        <details
                            className="da-card group xl:hidden"
                            data-test="to-schedule-phone"
                        >
                            <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                                <span className="flex-1">
                                    {t('calendar.to_schedule_count', {
                                        count: unscheduled.length,
                                    })}
                                </span>
                                <ChevronDown className="size-5 transition-transform group-open:rotate-180" />
                            </summary>
                            <div className="border-t p-3">{toSchedule}</div>
                        </details>

                        <JobFilters
                            state={jobFilters}
                            total={searchResults?.total ?? null}
                            onChange={(next) => find(search, next)}
                        >
                            <SearchField
                                value={search}
                                placeholder={t('jobs.search')}
                                onSearch={(value) =>
                                    find(value, filterQuery(jobFilters))
                                }
                            />
                        </JobFilters>
                        {searchResults && (
                            <section data-test="calendar-search-results">
                                <JobSearchResults
                                    jobs={searchResults.data}
                                    total={searchResults.total}
                                    links={searchResults.links}
                                    filtered={jobFilters.chips.length > 0}
                                />
                            </section>
                        )}
                    </div>
                )}

                <PersonChips
                    lanes={lanes}
                    value={person}
                    onChange={(next) => {
                        stopTransfer();
                        choosePerson(next);
                    }}
                />

                {/* Tasks ("+ → Task") of the shown day(s), in their own colour. */}
                <TaskList
                    tasks={tasks.filter(
                        (task) => !personLane || task.user_id === personLane.id,
                    )}
                    onOpen={setEditingTask}
                    byDay={view !== 'day'}
                    showOwner={!worksAlone}
                />

                <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_18rem]">
                    <div
                        className="min-w-0 space-y-3"
                        data-test="calendar-schedule"
                        {...(view === 'map' ? {} : daySwipe)}
                    >
                        {view === 'map' ? (
                            <DayMap
                                visits={personVisits}
                                everyone={!personLane}
                                onOpen={open}
                            />
                        ) : (
                            shownLanes.map((lane) => (
                                <section
                                    key={lane.id ?? 'unassigned'}
                                    className="space-y-2"
                                    aria-label={
                                        lane.name ?? t('calendar.unassigned')
                                    }
                                    data-test="person-schedule"
                                    data-person={lane.id ?? 'unassigned'}
                                >
                                    {view === 'week' ? (
                                        <>
                                            <h2 className="flex items-baseline gap-2 text-sm font-semibold">
                                                <span className="truncate">
                                                    {lane.name ??
                                                        t(
                                                            'calendar.unassigned',
                                                        )}
                                                    {lane.inactive && ' *'}
                                                </span>
                                                <span
                                                    className="shrink-0 text-xs font-normal text-muted-foreground"
                                                    data-test="lane-count"
                                                >
                                                    {countLabel(lane)}
                                                </span>
                                            </h2>
                                            <div className="-mx-2.5 sm:mx-0">
                                                <WeekGrid
                                                    onEmptySlot={
                                                        canBook && !canDispatch
                                                            ? (day, minutes) =>
                                                                  bookSlot(
                                                                      lane,
                                                                      minutes,
                                                                      day,
                                                                  )
                                                            : undefined
                                                    }
                                                    lane={lane}
                                                    days={days}
                                                    today={today}
                                                    visits={visits}
                                                    noTime={noTime}
                                                    noDate={noDate}
                                                    hours={hours}
                                                    nowMinutes={nowMinutes}
                                                    travelBuffer={travelBuffer}
                                                    dragging={dragging}
                                                    onVisitDragStart={dragVisit}
                                                    onDragEnd={endDrag}
                                                    onVisitTouchStart={
                                                        touchVisit
                                                    }
                                                    onJobDragStart={dragJob}
                                                    onJobTouchStart={touchJob}
                                                    onDrop={drop}
                                                    onOpen={open}
                                                    onOpenJob={openJob}
                                                    onOpenDay={(day) =>
                                                        !touch.consumeClick() &&
                                                        go({
                                                            view: 'day',
                                                            date: day,
                                                        })
                                                    }
                                                />
                                            </div>
                                        </>
                                    ) : (
                                        <>
                                            <NoTimeStrip
                                                days={days}
                                                today={today}
                                                noTime={{
                                                    [date]: laneJobs(
                                                        noTime[date] ?? [],
                                                        lane,
                                                    ),
                                                }}
                                                noDate={laneJobs(noDate, lane)}
                                                onOpen={openJob}
                                                onDragStart={dragJob}
                                                onDragEnd={endDrag}
                                                onTouchStart={touchJob}
                                            />
                                            <DayGrid
                                                date={date}
                                                lanes={[lane]}
                                                counts={countLabel}
                                                nowMinutes={
                                                    date === today
                                                        ? nowMinutes
                                                        : null
                                                }
                                                onEmptySlot={
                                                    canBook
                                                        ? bookSlot
                                                        : undefined
                                                }
                                                visits={visits}
                                                hours={hours}
                                                travelBuffer={travelBuffer}
                                                dragging={dragging}
                                                onVisitDragStart={dragVisit}
                                                onDragEnd={endDrag}
                                                onVisitTouchStart={touchVisit}
                                                onDrop={drop}
                                                onOpen={open}
                                                transferLane={transferLane}
                                                selected={selected}
                                                onTransfer={
                                                    worksAlone || !canDispatch
                                                        ? undefined
                                                        : (from) => {
                                                              setSelected([]);
                                                              setTransferLane(
                                                                  from.id,
                                                              );
                                                          }
                                                }
                                                onToggle={(visit) =>
                                                    setSelected((ids) =>
                                                        ids.includes(visit.id)
                                                            ? ids.filter(
                                                                  (id) =>
                                                                      id !==
                                                                      visit.id,
                                                              )
                                                            : [
                                                                  ...ids,
                                                                  visit.id,
                                                              ],
                                                    )
                                                }
                                            />
                                        </>
                                    )}
                                </section>
                            ))
                        )}
                    </div>

                    <aside className="space-y-4">
                        {canDispatch && (
                            <section className="da-card hidden space-y-2 p-3 xl:block">
                                <h2 className="text-sm font-medium">
                                    {t('calendar.to_schedule')}
                                </h2>
                                {toSchedule}
                            </section>
                        )}

                        {view === 'day' && (
                            <section className="space-y-3 rounded-lg border p-3">
                                <div>
                                    <h2 className="text-sm font-medium">
                                        {t('calendar.route')}
                                    </h2>
                                    <p className="text-xs text-muted-foreground">
                                        {t('calendar.route_hint')}
                                    </p>
                                </div>
                                {people.map((lane) => {
                                    const stops = dayOrder(
                                        visits.filter(
                                            (v) =>
                                                v.date === date &&
                                                inLane(v, lane),
                                        ),
                                    );

                                    if (stops.length === 0) {
                                        return null;
                                    }

                                    const addresses = stops
                                        .map(
                                            (v) =>
                                                v.job.nav_address ||
                                                v.job.address,
                                        )
                                        .filter((a): a is string => !!a);

                                    return (
                                        <div
                                            key={lane.id}
                                            className="space-y-1"
                                        >
                                            <h3 className="text-sm font-medium">
                                                {lane.name}
                                            </h3>
                                            <ol className="space-y-1 text-xs">
                                                {stops.map((v, i) => (
                                                    <li
                                                        key={v.id}
                                                        className="flex gap-2"
                                                    >
                                                        <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-primary text-[10px] text-primary-foreground">
                                                            {i + 1}
                                                        </span>
                                                        <span className="min-w-0">
                                                            <span className="font-medium">
                                                                {clock.range(
                                                                    v.start_time,
                                                                    v.end_time,
                                                                )}{' '}
                                                                {v.job.customer}
                                                            </span>
                                                            <span className="block text-muted-foreground">
                                                                {v.job
                                                                    .address || (
                                                                    <NoAddressBadge />
                                                                )}
                                                            </span>
                                                        </span>
                                                    </li>
                                                ))}
                                            </ol>
                                            {addresses.length > 0 && (
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <a
                                                        href={routeUrl(
                                                            addresses,
                                                        )}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                    >
                                                        <Navigation />{' '}
                                                        {t(
                                                            'calendar.open_route',
                                                        )}
                                                    </a>
                                                </Button>
                                            )}
                                        </div>
                                    );
                                })}
                                {!visits.some((v) => v.date === date) && (
                                    <p className="text-sm text-muted-foreground">
                                        {t('calendar.no_route')}
                                    </p>
                                )}
                            </section>
                        )}
                    </aside>
                </div>
            </div>

            <Sheet open={filtersOpen} onOpenChange={setFiltersOpen}>
                <SheetContent
                    side="bottom"
                    className="gap-3 px-4 pt-4"
                    data-test="calendar-filters-sheet"
                >
                    <SheetHeader className="p-0 pr-12">
                        <SheetTitle>{t('calendar.filters')}</SheetTitle>
                        <SheetDescription className="sr-only">
                            {t('calendar.filters')}
                        </SheetDescription>
                    </SheetHeader>
                    <label className="flex min-h-11 items-center gap-2 text-sm">
                        <Checkbox
                            checked={showCompleted}
                            onCheckedChange={(c) => toggleCompleted(c === true)}
                        />
                        {t('calendar.show_completed')}
                        {!showCompleted && hiddenCount > 0 && (
                            <span className="text-muted-foreground">
                                ({hiddenCount})
                            </span>
                        )}
                    </label>
                    <p className="flex items-center gap-2 pb-[env(safe-area-inset-bottom)] text-xs text-muted-foreground">
                        <span
                            className="inline-block h-4 w-8 rounded"
                            style={{
                                backgroundImage:
                                    'repeating-linear-gradient(135deg, var(--muted-foreground) 0 1px, transparent 1px 6px)',
                            }}
                        />
                        {t('calendar.travel_buffer', {
                            minutes: travelBuffer,
                        })}
                    </p>
                </SheetContent>
            </Sheet>

            {touch.ghost && (
                <div
                    className="pointer-events-none fixed z-50 max-w-48 -translate-x-1/2 -translate-y-full rounded-md border-l-4 border-l-primary bg-card px-2 py-1 text-xs font-medium shadow-lg"
                    style={{ left: touch.ghost.x, top: touch.ghost.y - 12 }}
                >
                    {touch.ghost.label}
                </div>
            )}

            <Dialog
                open={details !== null}
                onOpenChange={(open) => !open && setDetails(null)}
            >
                <DialogContent className="sm:max-w-md">
                    {details && (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    #{details.job.number} {details.job.customer}
                                </DialogTitle>
                                <DialogDescription>
                                    {dayLabel(details.date, locale)} ·{' '}
                                    {clock.range(
                                        details.start_time,
                                        details.end_time,
                                    )}
                                </DialogDescription>
                            </DialogHeader>
                            <div className="space-y-2 text-sm">
                                <div className="flex flex-wrap gap-2">
                                    <StatusBadge
                                        status={details.job.status}
                                        label={details.job.status_label}
                                    />
                                    <NewMessagesBadge
                                        count={details.job.new_messages}
                                    />
                                    <span className="text-muted-foreground">
                                        {details.job.job_type_label}
                                        {details.job.appliances.length > 0 &&
                                            ` · ${details.job.appliances.join(', ')}`}
                                    </span>
                                </div>
                                {details.job.address ? (
                                    <p className="flex gap-2">
                                        <MapPin className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                        {details.job.address}
                                    </p>
                                ) : (
                                    <NoAddressBadge />
                                )}
                                <ContactLines contacts={details.job.contacts} />
                                {details.together ? (
                                    <TogetherLine names={details.together} />
                                ) : (
                                    <p className="text-muted-foreground">
                                        {details.assignees[0]?.name ??
                                            t('calendar.unassigned')}
                                    </p>
                                )}
                                {details.conflict && (
                                    <p className="flex gap-2 text-destructive">
                                        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                        {t('calendar.conflict', {
                                            minutes: travelBuffer,
                                        })}
                                    </p>
                                )}
                                {canDispatch && !details.movable && (
                                    <p className="text-xs text-muted-foreground">
                                        {t('calendar.not_movable')}
                                    </p>
                                )}
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <Button asChild variant="outline">
                                    <Link href={showJob(details.job.id)}>
                                        {t('calendar.open_job')}
                                    </Link>
                                </Button>
                                {canDispatch && (
                                    <Button
                                        onClick={() => {
                                            setEditing(details);
                                            setDetails(null);
                                        }}
                                    >
                                        <Pencil /> {t('jobs.edit_visit')}
                                    </Button>
                                )}
                            </div>
                            {canDispatch && (
                                <Button
                                    asChild
                                    variant="outline"
                                    className="w-full border-violet-300"
                                >
                                    <Link
                                        href={showJob(details.job.id, {
                                            query: { voice_edit: 1 },
                                        })}
                                        data-test="edit-by-voice"
                                    >
                                        <Mic />{' '}
                                        {t('automation.quick_edit.open')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    )}
                </DialogContent>
            </Dialog>

            {transferLane !== undefined && view === 'day' && (
                <StickyActionBar>
                    <p
                        className="flex min-h-12 items-center text-sm font-medium"
                        role="status"
                        data-test="transfer-status"
                    >
                        {selected.length > 0
                            ? t('jobs.transfer.selected', {
                                  count: selected.length,
                              })
                            : t('jobs.transfer.select_hint')}
                    </p>
                    <Button
                        disabled={selected.length === 0}
                        onClick={() => setMoveOpen(true)}
                        data-test="transfer-move"
                    >
                        {t('jobs.transfer.move_to')}
                    </Button>
                    <Button variant="outline" onClick={stopTransfer}>
                        {t('jobs.transfer.done')}
                    </Button>
                </StickyActionBar>
            )}
            <TechnicianPicker
                open={moveOpen}
                onOpenChange={setMoveOpen}
                date={date}
                window={
                    oneSelected
                        ? {
                              start: oneSelected.start_time,
                              end: oneSelected.end_time,
                          }
                        : null
                }
                excludeVisitIds={selected}
                excludeUserId={transferLane ?? null}
                title={t('jobs.transfer.move_title', {
                    count: selected.length,
                })}
                onPick={moveSelected}
            />

            <VisitDialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
                jobId={editing?.job.id ?? 0}
                visit={editing}
                today={date}
                assignableUsers={assignableUsers}
                stayOnPage
            />

            <VisitDialog
                open={scheduling !== null}
                onOpenChange={(open) => !open && setScheduling(null)}
                jobId={scheduling?.id ?? 0}
                visit={null}
                today={date}
                assignableUsers={assignableUsers}
                initial={{
                    start_time: toTime(hours.start * 60),
                    end_time: toTime(hours.start * 60 + NEW_WINDOW),
                }}
                stayOnPage
            />

            <TaskSheet
                open={editingTask !== null}
                onOpenChange={(open) => !open && setEditingTask(null)}
                task={editingTask}
            />
        </>
    );
}

CalendarPage.layout = {
    breadcrumbs: [{ title: 'calendar.title', href: calendar() }],
};

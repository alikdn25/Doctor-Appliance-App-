import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    CalendarDays,
    Car,
    CheckCircle2,
    Download,
    PackageCheck,
    Play,
    Search,
    User,
    UserX,
    Mic,
    Plus,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { SettlementTodayCard } from '@/components/cabinet/today-card';
import type { SettlementResult } from '@/components/cabinet/types';
import type { AvatarIcon } from '@/components/customers/customer-avatar';
import { InboxHeaderButton } from '@/components/inbox-header-button';
import { cardButton, JobCard } from '@/components/jobs/job-card';
import type { JobCardData } from '@/components/jobs/job-card';
import { JobAddressSheet } from '@/components/jobs/job-address-sheet';
import type { Paginated } from '@/components/pagination-links';
import { filterQuery, JobFilters } from '@/components/jobs/job-filters';
import type { JobFilterState } from '@/components/jobs/job-filters';
import { JobSearchResults } from '@/components/jobs/job-search-results';
import { StrictBadge } from '@/components/jobs/job-outcome';
import { TechnicianPicker } from '@/components/jobs/technician-picker';
import { TodoCard } from '@/components/tasks/todo-card';
import { TaskSheet } from '@/components/tasks/task-sheet';
import type { TaskDraft, TaskItem } from '@/components/tasks/types';
import { MicButton } from '@/components/ui/mic-button';
import { xsrfToken } from '@/lib/http';
import type { JobRow, Visit } from '@/components/jobs/types';
import { openSmsApp } from '@/components/messaging/job-messaging';
import { headerButtonClass, ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { DayNav } from '@/components/ui/day-nav';
import { FilterChips } from '@/components/ui/filter-chips';
import { Input } from '@/components/ui/input';
import { ListRow } from '@/components/ui/list-row';
import { SegmentedControl } from '@/components/ui/segmented-control';
import { useInstallPrompt } from '@/hooks/use-install-prompt';
import { useCompanyTime } from '@/lib/datetime';
import { currentPosition } from '@/lib/geo';
import { useDaySwipe } from '@/hooks/use-day-swipe';
import { useTrans } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { filterByStatus, statusChips } from '@/lib/status-chips';
import { cn } from '@/lib/utils';
import { calendar } from '@/routes';
import { mine, show, technician } from '@/routes/jobs';
import { parse as parseTask } from '@/routes/tasks';
import { finishScreen, onMyWay, start } from '@/routes/visits';

type MyVisit = Visit & {
    can_work?: boolean;
    can_finish?: boolean;
    can_edit?: boolean;
    on_my_way_sms?: { to: string; body: string } | null;
    job: {
        id: number;
        number: number;
        status: string;
        status_label: string;
        job_type_label: string;
        visit_type: string;
        visit_type_label: string;
        bring: { done: number; total: number } | null;
        customer: string | null;
        customer_icon: AvatarIcon;
        phone: string | null;
        address: string | null;
        appliances: string[];
        appliance_types: string[];
        picture: string | null;
        problem: string | null;
        new_messages?: number;
    };
};

type Tab = 'day' | 'completed';

/** A job without a time (owner's task of November 25): it opens the job to set a time. */
type UntimedJob = JobCardData & {
    id: number;
    assignees: string[];
    together?: string[] | null;
};

type Feed = 'all' | 'jobs' | 'todo';

type FeedItem =
    | { kind: 'task'; task: TaskItem }
    | { kind: 'job'; visit: MyVisit };

/** Status filter chips appear only on a busy day. */
const CHIPS_FROM = 4;

/** "2026-10-09" moved by whole days. */
const shiftDay = (ymd: string, by: number) => {
    const date = new Date(`${ymd}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + by);

    return date.toISOString().slice(0, 10);
};

/**
 * My Jobs (UX-REDESIGN §6.1, §24): [Day | Completed] with ‹ date › on one line, the day in one sentence
 * ("3 jobs · next at 1 p.m."), compact cards with Navigate, Call and the visit step (On my way, Start job,
 * Finish visit) and the next job outlined. Trips and tasks start from the round "+" (CreateFab).
 */
export default function MyJobs({
    tab,
    date,
    today,
    search: initialSearch = '',
    visits,
    othersOnDay = 0,
    tasks = [],
    canTasks = false,
    noTime = [],
    noDate = [],
    mySettlement = null,
    jobFilters,
    searchResults = null,
    searchTasks = [],
}: {
    tab: Tab;
    /** A search (December 8 task): every job of the company on any date, and the matching to-dos. */
    jobFilters: JobFilterState;
    searchResults?: {
        data: JobRow[];
        total: number;
        links: Paginated<JobRow>['links'];
    } | null;
    searchTasks?: TaskItem[];
    /** Jobs of the day without a time (first, marked No time). */
    noTime?: UntimedJob[];
    /** Jobs with no day yet (today only, marked No date). */
    noDate?: UntimedJob[];
    /** A technician's "Ready to be paid", on today's list only. */
    mySettlement?: SettlementResult | null;
    canTasks?: boolean;
    tasks?: TaskItem[];
    othersOnDay?: number;
    date: string;
    today: string;
    search?: string;
    visits: MyVisit[];
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const install = useInstallPrompt();
    // All / Jobs / To Do over the feed: "All" every time the screen opens (nothing is kept).
    const [feed, setFeed] = useState<Feed>('all');
    const showJobs = !canTasks || feed !== 'todo';
    const showTodo = canTasks && tab === 'day' && feed !== 'jobs';
    const [newTask, setNewTask] = useState<{ draft: TaskDraft | null } | null>(
        null,
    );
    const [quickTask, setQuickTask] = useState('');
    const [quickBusy, setQuickBusy] = useState(false);
    const [quickNote, setQuickNote] = useState<string | null>(null);
    const readQuickTask = async () => {
        const text = quickTask.trim();
        if (text === '') {
            setNewTask({ draft: null });
            return;
        }
        setQuickBusy(true);
        setQuickNote(null);
        try {
            const response = await fetch(parseTask().url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({ text }),
            });
            const body = (await response.json()) as {
                task?: TaskDraft;
                message?: string;
            };
            if (body.task) {
                setQuickTask('');
                setNewTask({ draft: body.task });
            } else {
                setQuickNote(body.message ?? t('tasks.parse_failed'));
                setNewTask({
                    draft: {
                        title: text.slice(0, 160),
                        task_date: date,
                        all_day: true,
                        start_time: null,
                        address: null,
                        kind: null,
                    },
                });
            }
        } catch {
            setQuickNote(t('tasks.parse_failed'));
        } finally {
            setQuickBusy(false);
        }
    };
    const { auth } = usePage().props;
    // The search runs on the server over both tabs; it stays open while switching tabs.
    const [searchOpen, setSearchOpen] = useState(
        initialSearch !== '' || jobFilters.chips.length > 0,
    );
    const [search, setSearch] = useState(initialSearch);
    const [busy, setBusy] = useState<number | null>(null);
    const firstRender = useRef(true);
    const term = search.trim();
    const query = (next: { tab: Tab; date?: string }) => ({
        tab: next.tab,
        ...(next.tab === 'day' && next.date && next.date !== today
            ? { date: next.date }
            : {}),
        ...(term ? { search: term } : {}),
        ...filterQuery(jobFilters),
    });

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timer = setTimeout(() => {
            router.get(mine().url, query({ tab, date }), {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            });
        }, 350);
        return () => clearTimeout(timer);
    }, [search]);

    const filterBy = (next: Record<string, string>, text = term) =>
        router.get(
            mine().url,
            {
                tab,
                ...(tab === 'day' && date !== today ? { date } : {}),
                ...(text ? { search: text } : {}),
                ...next,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const [status, setStatus] = useState('');
    // "Not assigned" (office, team mode): one tap opens the technician choice.
    const canAssign =
        (auth.can?.viewJobs ?? false) && !auth.company?.works_alone;
    const [assigning, setAssigning] = useState<MyVisit | null>(null);
    // A job booked without an address: Navigate and On my way open the address entry first.
    const [addressFor, setAddressFor] = useState<number | null>(null);
    // A plain date: formatted as it is, without a time zone.
    const plainDay = (options: Intl.DateTimeFormatOptions) =>
        new Intl.DateTimeFormat(auth.company?.locale ?? 'en-US', {
            ...options,
            timeZone: 'UTC',
        }).format(new Date(`${date}T00:00:00Z`));
    // The header already shows the date; the label stays short so the row fits a phone.
    const dayLabel =
        date === today
            ? t('jobs.tabs.today')
            : plainDay({ weekday: 'short', month: 'short', day: 'numeric' });
    const goTo = (next: { tab: Tab; date?: string }) =>
        router.get(mine().url, query(next), { preserveScroll: true });
    // Swipe left / right on the day's list: the next / previous day at once (December 3 task).
    const swipe = useDaySwipe((step) =>
        goTo({ tab: 'day', date: shiftDay(date, step) }),
    );
    const daySwipe = tab === 'day' ? swipe : {};

    // Status chips over every card of the feed: timed jobs, "No time" and "No date" (December 3 task); a tap shows
    // only that status (untimed cards included), a second tap shows all.
    const chips = statusChips([
        ...visits.map((visit) => visit.job),
        ...noDate,
        ...noTime,
    ]);
    const showChips = chips.total >= CHIPS_FROM;
    const chipStatus = showChips ? status : '';
    const shown = filterByStatus(visits, chipStatus, (v) => v.job.status);
    const shownNoDate = filterByStatus(noDate, chipStatus, (j) => j.status);
    const shownNoTime = filterByStatus(noTime, chipStatus, (j) => j.status);

    const now = Date.now();
    const overdue = (visit: MyVisit) =>
        visit.status === 'scheduled' &&
        new Date(visit.scheduled_end).getTime() < now;
    // The next job: the one under way, else the first still to come (or late) on this day.
    const next =
        tab === 'day'
            ? (visits.find((v) =>
                  ['on_the_way', 'in_progress'].includes(v.status),
              ) ?? visits.find((v) => v.status === 'scheduled'))
            : undefined;
    const summary =
        tab === 'completed'
            ? `${t('jobs.mine_summary.last_30_days')} · ${t('jobs.mine_summary.jobs', { count: visits.length })}`
            : [
                  t('jobs.mine_summary.jobs', { count: visits.length }),
                  next?.status === 'scheduled' &&
                      t('jobs.mine_summary.next_at', {
                          time: time.time(next.scheduled_start),
                      }),
              ]
                  .filter(Boolean)
                  .join(' · ');

    const act = (visit: MyVisit, url: string, data: object = {}) => {
        setBusy(visit.id);
        router.post(url, data as never, {
            preserveScroll: true,
            onError: (errors) =>
                toast.error(String(Object.values(errors)[0] ?? '')),
            onFinish: () => setBusy(null),
        });
    };

    const step = (visit: MyVisit) => {
        if (tab !== 'day') {
            return undefined;
        }
        // Finish visit of a started visit: also once the job is paid.
        if (visit.status === 'in_progress' && visit.can_finish) {
            return (
                <Button
                    variant="outline"
                    className={cardButton}
                    asChild
                    data-test="card-finish"
                >
                    <Link href={finishScreen(visit.id)}>
                        <CheckCircle2 /> {t('jobs.actions.complete')}
                    </Link>
                </Button>
            );
        }
        if (!visit.can_work) {
            return undefined;
        }
        const props = {
            variant: 'outline' as const,
            className: cardButton,
            loading: busy === visit.id,
        };

        if (visit.status === 'scheduled') {
            return (
                <Button
                    {...props}
                    data-test="card-on-my-way"
                    onClick={() => {
                        if (!visit.job.address) {
                            setAddressFor(visit.job.id);
                            return;
                        }
                        // From the technician's phone: the messages app opens with the text ready.
                        const sms = visit.on_my_way_sms;
                        if (sms) {
                            act(visit, onMyWay(visit.id).url, {
                                phone_sms: sms,
                            });
                            openSmsApp(sms.to, sms.body);

                            return;
                        }
                        // The app texts the customer: with the drive time from here when the phone knows where it is.
                        setBusy(visit.id);
                        void currentPosition().then((position) =>
                            act(visit, onMyWay(visit.id).url, position ?? {}),
                        );
                    }}
                >
                    <Car /> {t('jobs.actions.on_my_way')}
                </Button>
            );
        }

        if (visit.status === 'on_the_way') {
            return (
                <Button
                    {...props}
                    onClick={() => act(visit, start(visit.id).url)}
                >
                    <Play /> {t('jobs.actions.start')}
                </Button>
            );
        }

        return undefined;
    };

    // One job card of the feed (a blue stripe; to-dos have a yellow one).
    const jobCard = (visit: MyVisit) => (
        <JobCard
            stripe
            key={visit.id}
            job={visit.job}
            href={show(visit.job.id)}
            accent={visit.id === next?.id}
            overdue={tab === 'day' && overdue(visit)}
            action={step(visit)}
            together={visit.together}
            onAddAddress={
                visit.can_work ? () => setAddressFor(visit.job.id) : undefined
            }
            below={
                <>
                    {visit.can_edit && (
                        <Link
                            href={show(visit.job.id, {
                                query: {
                                    voice_edit: 1,
                                },
                            })}
                            className="mx-3 mb-2 flex min-h-10 items-center gap-1.5 text-sm font-semibold text-violet-700 underline-offset-4 hover:underline"
                            data-test="edit-by-voice"
                        >
                            <Mic className="size-4" />
                            {t('automation.quick_edit.open')}
                        </Link>
                    )}
                    {/* Who goes: one tap opens the choice, several people can go together (December 23 task). */}
                    {visit.assignees.length > 0 &&
                        canAssign &&
                        tab === 'day' && (
                            <button
                                type="button"
                                className="mx-3 mb-2 flex min-h-10 max-w-[calc(100%-1.5rem)] min-w-0 items-center gap-1.5 text-left text-sm font-semibold text-link underline-offset-4 hover:underline"
                                onClick={() => setAssigning(visit)}
                                data-test="card-technician"
                            >
                                <User className="size-4 shrink-0" />
                                <span className="truncate">
                                    {t('jobs.technician.label')}:{' '}
                                    {visit.assignees
                                        .map((a) => a.name)
                                        .join(', ')}
                                </span>
                            </button>
                        )}
                    {visit.assignees.length === 0 &&
                        !auth.company?.works_alone &&
                        (canAssign ? (
                            <button
                                type="button"
                                className="mx-3 mb-2 flex min-h-10 items-center gap-1.5 text-sm font-semibold text-amber-700 underline-offset-4 hover:underline"
                                onClick={() => setAssigning(visit)}
                                data-test="not-assigned"
                            >
                                <UserX className="size-4" />
                                {t('jobs.not_assigned')}
                            </button>
                        ) : (
                            <span className="mx-3 mb-2 flex items-center gap-1.5 text-sm font-semibold text-amber-700">
                                <UserX className="size-4" />
                                {t('jobs.not_assigned')}
                            </span>
                        ))}
                </>
            }
            time={
                // Visits of the shown day show only the window; one still open from an earlier day shows its date.
                tab === 'day' && time.ymd(visit.scheduled_start) === date
                    ? time.shortRange(
                          visit.scheduled_start,
                          visit.scheduled_end,
                      )
                    : time.window(visit.scheduled_start, visit.scheduled_end)
            }
            extra={
                (visit.strict_arrival || visit.job.bring) && (
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 pt-0.5">
                        {visit.strict_arrival && <StrictBadge />}
                        {visit.job.bring && (
                            <span
                                className={cn(
                                    'flex items-center gap-1 font-medium',
                                    visit.job.bring.done < visit.job.bring.total
                                        ? 'text-amber-700'
                                        : 'text-emerald-700',
                                )}
                            >
                                <PackageCheck className="size-3.5" />
                                {t('jobs.bring.title')}:{' '}
                                {t('jobs.bring.loaded', {
                                    done: visit.job.bring.done,
                                    total: visit.job.bring.total,
                                })}
                            </span>
                        )}
                    </div>
                )
            }
        />
    );

    // The feed: to-dos without a time on top (anytimeTasks), then jobs in the day's order with each timed to-do
    // before the first job that starts later, then the to-dos already done at the end of the day.
    const dayTasks = showTodo ? tasks : [];
    const anytimeTasks = dayTasks.filter(
        (task) => !task.done && (task.all_day || !task.start_time),
    );
    const timedTasks = dayTasks
        .filter((task) => !task.done && !task.all_day && !!task.start_time)
        .sort((a, b) => (a.start_time ?? '').localeCompare(b.start_time ?? ''));
    const visitClock = (visit: MyVisit) =>
        time.ymd(visit.scheduled_start) === date ? visit.start_time : '00:00';
    const feedItems: FeedItem[] = [];
    let nextTask = 0;
    for (const visit of showJobs ? shown : []) {
        while (
            nextTask < timedTasks.length &&
            (timedTasks[nextTask].start_time ?? '') < visitClock(visit)
        ) {
            feedItems.push({ kind: 'task', task: timedTasks[nextTask++] });
        }
        feedItems.push({ kind: 'job', visit });
    }
    timedTasks
        .slice(nextTask)
        .forEach((task) => feedItems.push({ kind: 'task', task }));
    dayTasks
        .filter((task) => task.done)
        .forEach((task) => feedItems.push({ kind: 'task', task }));

    return (
        <>
            <Head title={t('jobs.my_jobs')} />

            <ScreenHeader
                title={t('jobs.my_jobs')}
                subtitle={plainDay({
                    weekday: 'short',
                    month: 'short',
                    day: 'numeric',
                })}
                actions={
                    <>
                        <InboxHeaderButton />
                        <button
                            type="button"
                            className={headerButtonClass}
                            aria-label={t('common.search')}
                            aria-expanded={searchOpen}
                            onClick={() => {
                                if (searchOpen) {
                                    setSearch('');
                                    if (jobFilters.chips.length > 0)
                                        filterBy({}, '');
                                }
                                setSearchOpen(!searchOpen);
                            }}
                        >
                            <Search className="size-5" />
                        </button>
                    </>
                }
            />

            <div className="mx-auto w-full max-w-2xl space-y-3 p-4 pb-24 sm:p-6">
                {install && (
                    <Button variant="outline" onClick={() => void install()}>
                        <Download /> {t('jobs.install.button')}
                    </Button>
                )}

                {searchOpen && (
                    <JobFilters
                        state={jobFilters}
                        total={searchResults?.total ?? null}
                        onChange={(next) => filterBy(next)}
                    >
                        <Input
                            type="search"
                            autoFocus
                            value={search}
                            placeholder={t('jobs.search')}
                            aria-label={t('common.search')}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </JobFilters>
                )}

                {/* A search looks at every job on any date (December 8 task): the day, the tabs and the feed filters
                    step aside until the field is cleared. */}
                {searchResults && (
                    <section className="space-y-3" data-test="mine-search">
                        <JobSearchResults
                            jobs={searchResults.data}
                            total={searchResults.total}
                            links={searchResults.links}
                            filtered={jobFilters.chips.length > 0}
                        />
                        {searchTasks.length > 0 && (
                            <div
                                className="space-y-2"
                                data-test="mine-search-tasks"
                            >
                                <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                    {t('jobs.search_tasks')}
                                </p>
                                <ul className="space-y-2">
                                    {searchTasks.map((task) => (
                                        <TodoCard key={task.id} task={task} />
                                    ))}
                                </ul>
                            </div>
                        )}
                    </section>
                )}

                {!searchResults && (
                    <>
                        {mySettlement && (
                            <SettlementTodayCard result={mySettlement} />
                        )}
                        {/* One row: [Day | Completed] and right next to it ‹ day › (plain text) and Today; no calendar icon. */}
                        <div
                            className="flex items-center gap-1"
                            data-test="mine-top-row"
                        >
                            <SegmentedControl
                                label={t('jobs.my_jobs')}
                                className="shrink-0"
                                itemClassName="px-1.5 min-[400px]:px-4"
                                value={tab}
                                onChange={(next) => goTo({ tab: next, date })}
                                options={[
                                    { value: 'day', label: t('jobs.tabs.day') },
                                    {
                                        value: 'completed',
                                        label: t('jobs.tabs.completed'),
                                    },
                                ]}
                            />
                            {tab === 'day' && (
                                <DayNav
                                    date={date}
                                    label={dayLabel}
                                    isToday={date === today}
                                    onPrevious={() =>
                                        goTo({
                                            tab: 'day',
                                            date: shiftDay(date, -1),
                                        })
                                    }
                                    onNext={() =>
                                        goTo({
                                            tab: 'day',
                                            date: shiftDay(date, 1),
                                        })
                                    }
                                    onToday={() =>
                                        goTo({ tab: 'day', date: today })
                                    }
                                    className="flex-1 justify-between"
                                    compact
                                    showToday={false}
                                    labels={{
                                        previous: t('jobs.tabs.previous_day'),
                                        next: t('jobs.tabs.next_day'),
                                        today: t('jobs.tabs.today'),
                                    }}
                                />
                            )}
                        </div>

                        {/* All / Jobs / To Do over one feed (owner's task of November 25); All every time the screen opens.
                            On another day "Today" sits at the right of this row, under the › arrow (December 16 task). */}
                        {tab === 'day' && (canTasks || date !== today) && (
                            <div className="flex items-center gap-2">
                                {tab === 'day' && canTasks && (
                                    <SegmentedControl
                                        label={t('tasks.feed.label')}
                                        value={feed}
                                        onChange={setFeed}
                                        options={[
                                            {
                                                value: 'all',
                                                label: t('tasks.feed.all'),
                                            },
                                            {
                                                value: 'jobs',
                                                label: t('tasks.feed.jobs'),
                                            },
                                            {
                                                value: 'todo',
                                                label: t('tasks.feed.todo'),
                                            },
                                        ]}
                                    />
                                )}
                                {date !== today && (
                                    <Button
                                        variant="tertiary"
                                        size="sm"
                                        className="ml-auto"
                                        onClick={() =>
                                            goTo({ tab: 'day', date: today })
                                        }
                                        data-test="day-today"
                                    >
                                        {t('jobs.tabs.today')}
                                    </Button>
                                )}
                            </div>
                        )}

                        <section
                            className="min-w-0 space-y-3"
                            data-test="today-feed"
                            {...daySwipe}
                        >
                            {showJobs && (
                                <p
                                    className="text-sm text-muted-foreground"
                                    data-test="day-summary"
                                >
                                    {summary}
                                </p>
                            )}

                            {showJobs && showChips && (
                                <FilterChips
                                    label={t('jobs.filters')}
                                    selected={status === '' ? [''] : [status]}
                                    onChange={(value) =>
                                        setStatus(value === status ? '' : value)
                                    }
                                    chips={[
                                        {
                                            value: '',
                                            label: t('jobs.all_statuses'),
                                            count: chips.total,
                                        },
                                        ...Object.keys(chips.counts).map(
                                            (value) => ({
                                                value,
                                                label: chips.labels[value],
                                                count: chips.counts[value],
                                            }),
                                        ),
                                    ]}
                                />
                            )}

                            {feed === 'todo' && (
                                <>
                                    <form
                                        className="flex items-center gap-2"
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            void readQuickTask();
                                        }}
                                    >
                                        <Input
                                            value={quickTask}
                                            maxLength={1000}
                                            placeholder={t(
                                                'tasks.quick_placeholder',
                                            )}
                                            aria-label={t(
                                                'tasks.quick_placeholder',
                                            )}
                                            onChange={(e) =>
                                                setQuickTask(e.target.value)
                                            }
                                            data-test="todo-quick"
                                        />
                                        <MicButton
                                            value={quickTask}
                                            onChange={setQuickTask}
                                        />
                                        {quickTask.trim() !== '' ? (
                                            <Button
                                                type="submit"
                                                size="sm"
                                                loading={quickBusy}
                                                data-test="todo-quick-fill"
                                            >
                                                {t('tasks.quick_fill')}
                                            </Button>
                                        ) : (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    setNewTask({ draft: null })
                                                }
                                                aria-label={t('tasks.add')}
                                                data-test="todo-add"
                                            >
                                                <Plus />
                                            </Button>
                                        )}
                                    </form>
                                    {quickNote && (
                                        <p className="text-xs text-muted-foreground">
                                            {quickNote}
                                        </p>
                                    )}
                                </>
                            )}

                            {/* To-dos without a time: their own block at the very top of the day. */}
                            {anytimeTasks.length > 0 && (
                                <div
                                    className="space-y-2"
                                    data-test="todo-anytime"
                                >
                                    <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        {t('tasks.feed.anytime')}
                                    </p>
                                    <ul className="space-y-2">
                                        {anytimeTasks.map((task) => (
                                            <TodoCard
                                                key={task.id}
                                                task={task}
                                            />
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {/* Jobs with no day yet, then the day's jobs without a time: first, before the timed ones. */}
                            {showJobs &&
                                (shownNoDate.length > 0 ||
                                    shownNoTime.length > 0) && (
                                    <ul
                                        className="space-y-3"
                                        data-test="untimed-jobs"
                                    >
                                        {[
                                            ...shownNoDate.map((job) => ({
                                                job,
                                                label: t(
                                                    'automation.today.no_date',
                                                ),
                                            })),
                                            ...shownNoTime.map((job) => ({
                                                job,
                                                label: t(
                                                    'automation.today.no_time',
                                                ),
                                            })),
                                        ].map(({ job, label }) => (
                                            <JobCard
                                                stripe
                                                key={`untimed-${job.id}`}
                                                job={job}
                                                href={show(job.id)}
                                                time={label}
                                                assignees={job.assignees}
                                                together={job.together}
                                            />
                                        ))}
                                    </ul>
                                )}

                            {feedItems.length === 0 &&
                                anytimeTasks.length === 0 &&
                                shownNoDate.length === 0 &&
                                shownNoTime.length === 0 && (
                                    <p className="da-card p-10 text-center text-sm text-muted-foreground">
                                        {feed === 'todo'
                                            ? t('tasks.feed.empty_todo')
                                            : term
                                              ? t('jobs.search_empty', {
                                                    search: term,
                                                })
                                              : tab === 'completed'
                                                ? t('jobs.mine_empty.completed')
                                                : date === today
                                                  ? t('jobs.mine_empty.today')
                                                  : t('jobs.mine_empty.day', {
                                                        date: time.dateOnly(
                                                            date,
                                                        ),
                                                    })}
                                    </p>
                                )}

                            <ul className="space-y-3" data-test="feed-list">
                                {feedItems.map((item) =>
                                    item.kind === 'task' ? (
                                        <TodoCard
                                            key={`task-${item.task.id}`}
                                            task={item.task}
                                        />
                                    ) : (
                                        jobCard(item.visit)
                                    ),
                                )}
                            </ul>

                            {showJobs && othersOnDay > 0 && (
                                <div className="da-card overflow-hidden">
                                    <ListRow
                                        href={calendar({
                                            query: { view: 'day', date },
                                        })}
                                        leading={
                                            <span className="da-soft inline-flex size-10 items-center justify-center rounded-[12px]">
                                                <CalendarDays className="size-5" />
                                            </span>
                                        }
                                        title={t('jobs.others_on_day', {
                                            count: othersOnDay,
                                        })}
                                        subtitle={t('nav.calendar')}
                                        chevron
                                    />
                                </div>
                            )}
                        </section>
                    </>
                )}
            </div>

            <TaskSheet
                open={newTask !== null}
                onOpenChange={(open) => !open && setNewTask(null)}
                date={date}
                draft={newTask?.draft ?? null}
            />

            {addressFor !== null && (
                <JobAddressSheet
                    open
                    onOpenChange={(open) => !open && setAddressFor(null)}
                    jobId={addressFor}
                    current=""
                    others={[]}
                />
            )}

            {canAssign && assigning && (
                <TechnicianPicker
                    open
                    onOpenChange={(open) => !open && setAssigning(null)}
                    date={time.ymd(assigning.scheduled_start)}
                    window={{
                        start: assigning.start_time,
                        end: assigning.end_time,
                    }}
                    excludeVisitIds={[assigning.id]}
                    currentIds={assigning.assignees.map((a) => a.id)}
                    onSave={(userIds) => {
                        const jobId = assigning.job.id;
                        setAssigning(null);
                        router.put(
                            technician(jobId).url,
                            { user_ids: userIds },
                            { preserveScroll: true },
                        );
                    }}
                />
            )}
        </>
    );
}

MyJobs.layout = {
    breadcrumbs: [{ title: 'jobs.my_jobs', href: mine() }],
};

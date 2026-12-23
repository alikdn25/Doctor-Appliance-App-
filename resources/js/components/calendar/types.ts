import type { JobContact } from '@/components/jobs/contact-lines';
import type { Visit } from '@/components/jobs/types';

export type CalendarVisit = Visit & {
    start_minutes: number;
    end_minutes: number;
    on_site_minutes: number;
    assignee_ids: number[];
    route_position: number | null;
    conflict: boolean;
    movable: boolean;
    job: {
        id: number;
        number: number;
        status: string;
        status_label: string;
        job_type_label: string;
        customer: string | null;
        address: string | null;
        /** Map links: only the street, city and region (December 3 task). */
        nav_address?: string | null;
        coordinates: { lat: number; lng: number } | null;
        appliances: string[];
        /** The first appliance's problem (December 18 task). */
        problem?: string | null;
        new_messages?: number;
        contacts?: JobContact[];
        /** Booked by the customer from a self-booking link. */
        self_booked?: boolean;
    };
};

export type Lane = {
    id: number | null;
    name: string | null;
    inactive: boolean;
    /** The person looking at the calendar. */
    me?: boolean;
};

export type UnscheduledJob = {
    id: number;
    number: number;
    status: string;
    status_label: string;
    job_type_label: string;
    customer: string | null;
    address: string | null;
    appliances: string[];
    /** The day of a job without a time ("No time"); null for "No date". */
    planned_date?: string | null;
    assignee_ids?: number[];
};

/** What is being dragged: an existing visit (from a lane) or a job waiting to be scheduled. */
export type DragItem =
    | {
          kind: 'visit';
          visit: CalendarVisit;
          fromLane: number | null;
          /** Minutes between the visit start and the point where it was grabbed. */
          grabOffset: number;
      }
    | { kind: 'job'; job: UnscheduledJob };

/** Visits of a lane: assigned to that person, or to nobody for the "unassigned" lane. */
export const inLane = (visit: CalendarVisit, lane: Lane) =>
    lane.id === null
        ? visit.assignee_ids.length === 0
        : visit.assignee_ids.includes(lane.id);

/** Jobs without a time of a lane: the people kept on the job, or nobody. */
export const jobInLane = (job: UnscheduledJob, lane: Lane) => {
    const people = job.assignee_ids ?? [];

    return lane.id === null ? people.length === 0 : people.includes(lane.id);
};

/**
 * Visits of one person's day, side by side where they overlap: each gets its column and how many columns its group of
 * overlapping visits has, so a visit alone keeps the whole width.
 */
export function sideBySide<
    V extends { start_minutes: number; end_minutes: number },
>(
    visits: V[],
    minMinutes = 0,
    endOf: (visit: V) => number = (visit) => visit.end_minutes,
): { visit: V; column: number; count: number }[] {
    const placed: { visit: V; column: number; count: number }[] = [];
    let group: typeof placed = [];
    let ends: number[] = [];
    const close = () => {
        group.forEach((item) => (item.count = ends.length));
        placed.push(...group);
        group = [];
        ends = [];
    };

    for (const visit of [...visits].sort(
        (a, b) =>
            a.start_minutes - b.start_minutes || a.end_minutes - b.end_minutes,
    )) {
        if (ends.length > 0 && Math.max(...ends) <= visit.start_minutes) {
            close();
        }
        let column = ends.findIndex((end) => end <= visit.start_minutes);
        if (column === -1) column = ends.push(0) - 1;
        ends[column] = Math.max(endOf(visit), visit.start_minutes + minMinutes);
        group.push({ visit, column, count: 1 });
    }
    close();

    return placed;
}

/**
 * One person's day in order: by the window, with the visits put in order on the map ("Apply") in their saved order
 * in the places such visits take (the same rule as the Map tab).
 */
export const dayOrder = (visits: CalendarVisit[]) => {
    const byTime = [...visits].sort(
        (a, b) =>
            a.date.localeCompare(b.date) ||
            a.start_minutes - b.start_minutes ||
            a.id - b.id,
    );
    const saved = byTime
        .filter((visit) => visit.route_position !== null)
        .sort(
            (a, b) =>
                (a.route_position ?? 0) - (b.route_position ?? 0) ||
                a.id - b.id,
        );
    let next = 0;

    return byTime.map((visit) =>
        visit.route_position !== null ? saved[next++] : visit,
    );
};

export const toTime = (minutes: number) => {
    const m = Math.max(0, Math.min(minutes, 24 * 60 - 15));

    return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
};

/** "Tue, Oct 6" for a "2026-10-06" calendar date (no timezone shift). */
export const dayLabel = (
    date: string,
    locale: string,
    options: Intl.DateTimeFormatOptions = {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
    },
) =>
    new Intl.DateTimeFormat(locale, { timeZone: 'UTC', ...options }).format(
        new Date(`${date}T12:00:00Z`),
    );

/**
 * Google Maps directions through the day's addresses in order (no API key needed).
 * The route starts from the phone's current location.
 */
export const routeUrl = (addresses: string[]) => {
    const stops = addresses.slice(0, 10);
    const destination = stops[stops.length - 1];
    const params = new URLSearchParams({
        api: '1',
        travelmode: 'driving',
        destination,
    });

    if (stops.length > 1) {
        params.set('waypoints', stops.slice(0, -1).join('|'));
    }

    return `https://www.google.com/maps/dir/?${params}`;
};

/**
 * Turn-by-turn driving to one place in Google Maps (opens the Maps app on a phone), from the current location.
 */
export const navigateUrl = (destination: string) =>
    `https://www.google.com/maps/dir/?${new URLSearchParams({
        api: '1',
        travelmode: 'driving',
        dir_action: 'navigate',
        destination,
    })}`;

import type { AvatarIcon } from '@/components/customers/customer-avatar';
import type { JobContact } from '@/components/jobs/contact-lines';

export type JobRow = {
    id: number;
    number: number;
    status: string;
    status_label: string;
    backlog_reason?: string;
    backlog_reason_label?: string;
    job_type_label: string;
    visit_type: string;
    visit_type_label: string;
    outcome: string | null;
    outcome_label: string | null;
    brand: string | null;
    customer: string | null;
    address: string | null;
    appliances: string[];
    customer_icon: AvatarIcon;
    phone: string | null;
    problem: string | null;
    picture: string | null;
    appliance_types: string[];
    visit: {
        scheduled_start: string;
        scheduled_end: string;
        strict_arrival: boolean;
        assignees: string[];
        /** Everyone's names when several people go together. */
        together?: string[] | null;
    } | null;
    contacts?: JobContact[];
    tenant?: { name: string | null; phone: string | null } | null;
    /** Invoiced so far, for people who see invoices. */
    total?: { amount: number; currency: string } | null;
    /** The day of a job without a time ("No time"). */
    planned_date?: string | null;
    /** Found by a search in the trash. */
    deleted?: boolean;
    /** Search results only (owner's task of November 26). */
    last_visit?: string | null;
    search_status?: 'open' | 'completed' | 'paid' | 'cancelled';
    search_status_label?: string;
};

export type ApplianceItem = {
    id: number;
    type: string;
    type_label: string;
    manufacturer: string | null;
    model_number: string | null;
    serial_number: string | null;
    under_warranty: boolean;
    removed: boolean;
    /** The name of an "Other" appliance (December 18 task). */
    name?: string | null;
    /** What is wrong with it on this job (job_appliance.problem). */
    problem?: string | null;
};

export type Visit = {
    id: number;
    status: string;
    status_label: string;
    scheduled_start: string;
    scheduled_end: string;
    date: string;
    start_time: string;
    end_time: string;
    estimated_duration_minutes: number | null;
    on_the_way_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    minutes_on_job: number | null;
    assignees: { id: number; name: string }[];
    strict_arrival: boolean;
    is_mine: boolean;
    together?: string[] | null;
};

export type Assignable = { id: number; name: string; role: string };

export const applianceTitle = (a: {
    manufacturer: string | null;
    type_label: string;
}) => [a.manufacturer, a.type_label].filter(Boolean).join(' ');

/** Work that is over (completed, invoiced, awaiting payment or paid): shown greyed out, hidden from the calendar by default. */
export const isFinishedJob = (status: string) =>
    ['completed', 'invoiced', 'awaiting_payment', 'paid'].includes(status);

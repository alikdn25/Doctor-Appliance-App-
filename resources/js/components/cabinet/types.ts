/** What the technician sees of a job: their own share, bonus and money back only. */
export type CabinetJob = {
    job_id: number;
    number: number;
    date: string | null;
    customer: string | null;
    url: string | null;
    status: 'ready' | 'paid_out' | 'waiting' | 'todo' | 'no_charge' | 'open';
    share: string | null;
    bonus: string | null;
    reimbursement: string | null;
};

export type CabinetStats = {
    records:
        | {
              kind: 'day' | 'week' | 'month';
              from: string;
              to: string;
              amount: string;
          }[]
        | null;
    reviews: { count: number; earned: string | null } | null;
    jobs: {
        count: number;
        medals: number[];
        next: number | null;
        left: number | null;
    } | null;
    total_earned: string | null;
};

export type PayoutHistoryRow = {
    id: number;
    paid_on: string;
    /** The shares and bonuses of the payout. */
    share: string;
    /** Money back for parts; null when there was none. */
    parts: string | null;
    /** Kept out of the cash, a cash debt taken off, cash paid back; null when there was none. */
    kept: string | null;
    deducted: string | null;
    returned: string | null;
    /** Transferred. */
    amount: string;
    method_label: string;
    jobs: {
        number: number | null;
        customer: string | null;
        share: string | null;
        bonus: string | null;
        reimbursement: string | null;
    }[];
};

/** The two amounts of every screen, never taken off one another. */
export type SettlementResult = {
    /** The company sends it to the technician. */
    electronic: string;
    /** The technician hands it over in cash. */
    owes: string;
};

export type SettlementLine = {
    date: string | null;
    customer: string | null;
    number: number | null;
    url: string | null;
    collected: string;
    /** Handed over or settled before; null when nothing was. */
    settled: string | null;
    keeps: string;
    owes: string;
    returned: string | null;
    electronic: string;
};

export type Settlement = SettlementResult & {
    share: string;
    /** Money back for the parts the technician bought. */
    parts: string;
    collected: string;
    keeps: string;
    settled: string | null;
    returned: string | null;
    owes_minor: number;
    owes_input: string;
    has_cash: boolean;
    lines: SettlementLine[];
};

export type HandedOver = {
    id: number;
    date: string;
    amount: string;
    note: string | null;
};

export type Cabinet = {
    /** New on every load; an old one means the screen came back from the browser history. */
    stamp: string;
    ready: string;
    settlement: Settlement;
    ready_parts: {
        shares: string | null;
        bonuses: string | null;
        reimbursements: string | null;
    };
    waiting: { amount: string; count: number };
    need_to_close: number;
    stats: CabinetStats;
    jobs: CabinetJob[];
    history: PayoutHistoryRow[];
};

export type ReviewReceived = {
    received: boolean;
    received_on: string | null;
    note: string | null;
    people: {
        user_id: number;
        name: string;
        received: boolean;
        amount: string;
        locked: boolean;
    }[];
};

/** The Owner's row: the job's money, what can be changed and what is ready for a payout. */
export type OwnerJob = CabinetJob & {
    revenue: string;
    expenses: string;
    profit: string;
    share_type: 'percent' | 'amount' | null;
    share_value: string | null;
    own_share: boolean;
    can_change: boolean;
    missing: boolean;
    over: string | null;
    review: ReviewReceived | null;
};

/** A job of the Payouts tab: what is ready now, in minor units. */
export type Payable = {
    /** The job; 0: cash without a job. */
    key: number;
    number: number | null;
    customer: string | null;
    ready_on: string | null;
    due: number;
    /** Money back for parts, a part of `due`. */
    parts: number;
    keeps: number;
    returned: number;
    electronic: number;
    share_due: string | null;
    bonus_due: string | null;
    reimbursement_due: string | null;
};

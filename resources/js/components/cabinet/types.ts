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
    /** The share, bonuses and money back of the payout. */
    share: string;
    /** Taken off for the cash the technician had; null when nothing was. */
    cash: string | null;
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

/** Who owes whom: the one result of every screen. */
export type SettlementResult = {
    state: 'to_technician' | 'to_company' | 'settled';
    amount: string;
};

export type Settlement = SettlementResult & {
    share: string;
    cash: string;
    cash_minor: number;
    cash_input: string;
    lines: {
        date: string;
        customer: string | null;
        number: number | null;
        url: string | null;
        amount: string;
    }[];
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
    payable: boolean;
    due: number;
    share_due: string | null;
    bonus_due: string | null;
    reimbursement_due: string | null;
    ready_on: string | null;
};

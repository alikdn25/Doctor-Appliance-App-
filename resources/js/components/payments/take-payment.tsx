import { Link } from '@inertiajs/react';
import {
    Banknote,
    CreditCard,
    Landmark,
    Loader2,
    Nfc,
    QrCode,
    RotateCcw,
    Split,
    WifiOff,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { CashFields, emptyCash } from '@/components/billing/cash-fields';
import type { CashSetup } from '@/components/billing/cash-fields';
import {
    currencyDecimals,
    fromMinor,
    toMinor,
    useMoney,
} from '@/components/billing/money';
import { PaymentLinkDialog } from '@/components/payments/payment-link-dialog';
import type { SentLink } from '@/components/payments/payment-link-dialog';
import {
    PaymentTotals,
    useTakesPayments,
} from '@/components/payments/payment-state';
import type { PaymentState } from '@/components/payments/payment-state';
import {
    InstallAppButton,
    PhoneReasonText,
} from '@/components/payments/phone-tap';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Input } from '@/components/ui/input';
import {
    checkPhone,
    ensureReaderAuthorized,
    hasCardReader,
    isAndroidBrowser,
    pairedReaders,
    readerError,
    readerErrorText,
    SquareReader,
} from '@/lib/card-reader';
import type {
    CardDevice,
    PhoneCheck,
    ReaderErrorInfo,
} from '@/lib/card-reader';
import { sendJson } from '@/lib/http';
import { useTrans } from '@/lib/i18n';
import { useOnline } from '@/lib/online';
import type { ServiceCall } from '@/lib/service-call';
import { uuid } from '@/lib/upload-queue';
import { cn } from '@/lib/utils';

export type ChargeScreen = {
    currency: string;
    taxes: { id: number; name: string; rate: string }[];
    default_tax_ids: number[];
    /** "Price includes tax" on a new screen: always off. */
    price_includes_tax: boolean;
    quick_amounts: { label: string; amount: string }[];
    /** The "Service call" chip's line (Company → Invoices). */
    service_call: ServiceCall;
    methods: { cash: boolean; e_transfer_label: string };
    /** Who may have the cash. */
    cash: CashSetup;
    reader: { connected: boolean; session_url: string; settings_url: string };
    urls: {
        preview: string;
        lookup: string;
        store: string;
        /** "Send payment link" on New charge makes its invoice first. */
        invoice: string;
        android: string;
    };
};

type Method = 'card_reader' | 'cash' | 'bank_transfer';

/** A payment recorded: its id, the Paid screen, and what is paid and left now. */
export type PaidResult = {
    payment_id: number;
    paid_url: string;
    state: PaymentState;
};

/** A card payment whose answer never came: Square is asked whether the card was charged. */
export type Checking = {
    status: 'checking';
    check_url: string;
    amount: number;
    currency: string;
};

type StoreResponse =
    | ({ status: 'paid' } & PaidResult)
    | {
          status: 'pending';
          reference: string;
          /** Square reference_id: the invoice number. */
          reference_id?: string | null;
          amount: number;
          currency: string;
          note: string;
          complete_url: string;
          fail_url: string;
          check_url: string;
      };

/** Quick parts of a split payment, in whole units of the currency; the usual limit of one tap is the second. */
const QUICK_PARTS = [200, 250];
const TAP_LIMIT = 250;

/** "$250.00" as "$250", "250,00 €" as "250 €". */
const wholeMoney = (text: string) => text.replace(/[.,]0+(?=\D*$)/, '');

async function post<T>(url: string, data: unknown): Promise<T> {
    const response = await sendJson(url, 'POST', data);
    const body = await response.json().catch(() => null);

    // A card payment without an answer yet: Square is asked before anything else.
    if (response.status === 409 && body?.status === 'checking') {
        throw Object.assign(new Error('checking'), {
            code: 'CHECKING',
            checking: body as Checking,
        });
    }

    if (!response.ok) {
        const first = body?.errors
            ? (Object.values(body.errors)[0] as string[])[0]
            : null;
        throw Object.assign(
            new Error(first ?? body?.message ?? response.statusText),
            { code: 'SERVER_SAID_NO' },
        );
    }

    return body as T;
}

/**
 * Sends the failed card payment to the server (kept on the charge and written to storage/logs/card-payments.log):
 * the SDK's code, message, debugCode, details, and the phone, Android, SDK version, app build and environment.
 */
async function reportFailure(
    failUrl: string,
    info: ReaderErrorInfo,
): Promise<Checking | null> {
    let data = info.data;
    if (!data.sdkVersion) {
        // Errors raised on the web side (permissions, Square not connected) carry no diagnostics: ask the plugin.
        data = {
            ...(await SquareReader.diagnostics().catch(() => ({}))),
            ...data,
        };
    }

    const answer = await sendJson(failUrl, 'POST', {
        error: `${info.code}: ${info.message}`,
        code: info.code,
        message: info.message,
        debug_code: data.debugCode ?? null,
        debug_message: data.debugMessage ?? null,
        details: data.details ?? [],
        sdk_version: data.sdkVersion ?? null,
        device: data.device ?? null,
        android: data.android ?? null,
        app_version: data.appVersion ?? null,
        app_build: data.appBuild ?? null,
        application_id: data.applicationId ?? null,
        signing_sha256: data.signingSha256 ?? null,
        nfc: data.nfc ?? null,
        environment: data.environment ?? null,
        sdk_location_id: data.sdkLocationId ?? null,
        sdk_location_name: data.sdkLocationName ?? null,
        raw: data.raw ?? null,
    })
        .then((r) => r.json())
        .catch(() => null);

    // The connection broke in the middle: maybe charged.
    return answer?.status === 'checking' ? (answer as Checking) : null;
}

/** What the person sees when the reader or Square says no. */
export function cardErrorKey(code: string): string {
    const upper = code.toUpperCase();
    if (upper.includes('CANCEL')) return 'charges.take.cancelled';
    if (upper.includes('DECLIN')) return 'charges.take.declined';
    if (upper.includes('NETWORK') || upper === 'OFFLINE')
        return 'charges.take.offline';

    return 'charges.take.reader_problem';
}

/**
 * The one Take payment screen (November 21, December 29 tasks) for a booking, an invoice, Close job and "+": Total,
 * Paid and Left to pay; the amount of this payment (all that is left, or a part with "Split payment": Half, 200, 250
 * or typed); then the ways: "Tap on this phone" and "Card reader" in the Android app, Cash, E-transfer and a payment
 * link. Every part is recorded at once and may be paid its own way. After a part: "$200 paid · $300 left" with "Next
 * payment" and "Finish later". A declined card offers the other ways. When the answer of a card payment is lost,
 * "Checking payment" asks Square first, so nothing is charged twice; each tap carries one key, so a double tap is one
 * charge.
 */
export function TakePayment({
    screen,
    state: initial,
    draft,
    checking: open = null,
    startSplit = false,
    afterPart = false,
    onPaid,
    onLater,
    onNotCharged,
    onStarted,
}: {
    screen: ChargeScreen;
    state: PaymentState;
    /** New charge before its invoice: what the server makes it from. */
    draft?: () => Record<string, unknown>;
    checking?: Checking | null;
    /** Opened by "Split payment". */
    startSplit?: boolean;
    /** A part was just paid in Close job: "paid · left" with Next payment first. */
    afterPart?: boolean;
    /** Everything is paid. */
    onPaid: (paid: PaidResult) => void;
    /** "Finish later" after a part, or "Done" with a payment link; `last` = the last payment taken here. */
    onLater: (state: PaymentState, last: PaidResult | null) => void;
    /** Square says the card of `checking` was not charged. */
    onNotCharged?: () => void;
    /** The invoice exists now (New charge). */
    onStarted?: () => void;
}) {
    const t = useTrans();
    const money = useMoney(initial.currency);
    const native = hasCardReader();
    const online = useOnline();
    const takes = useTakesPayments();
    const [state, setState] = useState(initial);
    const [last, setLast] = useState<PaidResult | null>(null);
    // After a part: what is paid and left, until "Next payment".
    const [between, setBetween] = useState(
        afterPart && initial.paid > 0 && initial.left > 0,
    );
    const [split, setSplit] = useState(startSplit);
    /** The amount of this payment as typed; null = all that is left. */
    const [part, setPart] = useState<string | null>(null);
    const [busy, setBusy] = useState<Method | 'link' | null>(null);
    const [device, setDevice] = useState<CardDevice>('reader');
    const [stage, setStage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    // The full SDK error (code, message, debugCode, details) under the plain message.
    const [errorDetails, setErrorDetails] = useState<string | null>(null);
    /** A card that did not go through: the other ways are offered at once. */
    const [cardFailed, setCardFailed] = useState<'declined' | 'other' | null>(
        null,
    );
    const [phoneCheck, setPhoneCheck] = useState<PhoneCheck | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [checking, setChecking] = useState<Checking | null>(open);
    const [confirm, setConfirm] = useState<'cash' | 'bank_transfer' | null>(
        null,
    );
    const [disconnect, setDisconnect] = useState(false);
    const [cash, setCash] = useState(emptyCash);
    const [link, setLink] = useState<SentLink | null>(null);
    const [paired, setPaired] = useState(false);
    // One key per payment tried; kept when the server's answer was lost, so the retry is the same charge.
    const key = useRef<string | null>(null);
    const running = useRef(false);

    const thisPayment =
        part === null ? state.left : toMinor(part, state.currency);
    const tooMuch = thisPayment > state.left;
    const factor = 10 ** currencyDecimals(state.currency);
    const tapLimit = wholeMoney(money(TAP_LIMIT * factor));

    // The paired reader connects as soon as the screen opens.
    useEffect(() => {
        if (!native || !screen.reader.connected) return;
        ensureReaderAuthorized(screen.reader.session_url)
            .then(pairedReaders)
            .then((readers) => setPaired(readers.length > 0))
            .catch(() => {});
    }, [native, screen.reader.connected, screen.reader.session_url]);

    const reset = () => {
        setError(null);
        setErrorDetails(null);
        setCardFailed(null);
        setPhoneCheck(null);
        setNotice(null);
    };

    const paid = (result: PaidResult) => {
        key.current = null;
        setState(result.state);
        onStarted?.();
        setLast(result);
        setPart(null);
        setSplit(false);
        reset();
        if (result.state.left <= 0) onPaid(result);
        else setBetween(true);
    };
    const paidNow = useRef(paid);
    paidNow.current = paid;
    const notCharged = useRef(onNotCharged);
    notCharged.current = onNotCharged;

    // "Checking payment": Square is asked again every few seconds until it is sure.
    const checkUrl = checking?.check_url;
    useEffect(() => {
        if (!checkUrl) return;
        let gone = false;
        let timer: number | undefined;
        const ask = async () => {
            try {
                const answer = await post<
                    | ({ status: 'paid' } & PaidResult)
                    | { status: 'none' | 'checking' }
                >(checkUrl, {});
                if (gone) return;
                if (answer.status === 'paid') {
                    setChecking(null);
                    paidNow.current(answer);
                    setNotice('charges.checking.found');

                    return;
                }
                if (answer.status === 'none') {
                    setChecking(null);
                    key.current = null;
                    setNotice('charges.checking.none');
                    notCharged.current?.();

                    return;
                }
            } catch {
                // No connection yet: asked again.
            }
            if (!gone) timer = window.setTimeout(() => void ask(), 3000);
        };
        void ask();

        return () => {
            gone = true;
            window.clearTimeout(timer);
        };
    }, [checkUrl]);

    const bodyFor = (method: Method, amount: string | null) => ({
        method,
        ...(state.invoice_id
            ? {
                  invoice_id: state.invoice_id,
                  amount: amount ?? fromMinor(state.left, state.currency),
              }
            : {
                  draft: draft?.() ?? {},
                  ...(amount !== null ? { amount } : {}),
              }),
    });

    const startCharge = async (
        method: Method,
        more: Record<string, unknown>,
    ): Promise<StoreResponse> => {
        key.current ??= uuid();
        try {
            return await post<StoreResponse>(screen.urls.store, {
                ...bodyFor(
                    method,
                    part === null
                        ? null
                        : fromMinor(thisPayment, state.currency),
                ),
                request_key: key.current,
                ...more,
            });
        } catch (e) {
            // The server answered: the next try is a new one. No answer: the same key again.
            if (readerError(e).code !== 'UNKNOWN') key.current = null;
            throw e;
        }
    };

    const failed = (e: unknown) => {
        const info = readerError(e);
        const found = (e as { checking?: Checking }).checking;
        if (found) {
            setChecking(found);

            return;
        }
        setError(
            t(
                navigator.onLine === false
                    ? 'charges.take.offline'
                    : info.code === 'SERVER_SAID_NO'
                      ? 'charges.take.failed'
                      : cardErrorKey(info.code),
                { error: info.message },
            ),
        );
    };

    const once = async (method: Method | 'link', work: () => Promise<void>) => {
        if (running.current) return;
        running.current = true;
        setBusy(method);
        reset();
        try {
            await work();
        } catch (e) {
            failed(e);
        } finally {
            running.current = false;
            setBusy(null);
            setStage(null);
        }
    };

    const byHand = (method: 'cash' | 'bank_transfer') =>
        once(method, async () => {
            const started = await startCharge(
                method,
                method === 'cash'
                    ? {
                          ...(cash.amount !== null
                              ? {
                                    amount: fromMinor(
                                        toMinor(cash.amount, state.currency),
                                        state.currency,
                                    ),
                                }
                              : {}),
                          cash_holder_id:
                              cash.holderId ?? screen.cash.holder_id,
                      }
                    : {},
            );
            if (started.status === 'paid') paid(started);
        });

    const byCard = (by: CardDevice, forget = false) =>
        once('card_reader', async () => {
            setDevice(by);

            if (by === 'phone') {
                setStage(t('charges.device.phone_connecting'));
                // Everything that can stop a tap is checked before a charge is started.
                const early = await checkPhone(screen.reader.session_url);
                if (!early.ready && early.reason !== 'not_ready') {
                    setPhoneCheck(early);

                    return;
                }
                if ((await pairedReaders()).length > 0) {
                    if (!forget) {
                        setDisconnect(true);

                        return;
                    }
                    await SquareReader.forgetReaders();
                    setPaired(false);
                }
                const ready = await checkPhone(screen.reader.session_url, {
                    waitMs: 20000,
                });
                if (!ready.ready || ready.reason === 'reader_paired') {
                    setPhoneCheck(
                        ready.ready
                            ? { ready: false, reason: 'not_ready' }
                            : ready,
                    );

                    return;
                }
            }

            if (by === 'reader') {
                setStage(t('charges.take.reader_connecting'));
                // Bluetooth and location are asked the first time the reader is used.
                const { granted } =
                    await SquareReader.requestReaderPermissions();
                if (!granted) {
                    throw Object.assign(
                        new Error(t('charges.reader.permissions')),
                        { code: 'PERMISSIONS' },
                    );
                }
                await ensureReaderAuthorized(screen.reader.session_url);
                // Without a reader Square would offer the phone instead.
                const readers = await pairedReaders();
                setPaired(readers.length > 0);
                if (readers.length === 0) {
                    setError(t('charges.device.no_reader'));

                    return;
                }
            }

            const started = await startCharge('card_reader', { device: by });
            if (started.status === 'paid') {
                paid(started);

                return;
            }

            let charged: string | null = null;
            try {
                setStage(
                    t(
                        by === 'phone'
                            ? 'charges.device.phone_waiting'
                            : 'charges.take.reader_waiting',
                    ),
                );
                const result = await SquareReader.charge({
                    amount: started.amount,
                    currency: started.currency,
                    referenceId: started.reference_id ?? started.reference,
                    note: started.note,
                    paymentAttemptId: started.reference,
                    device: by,
                });
                charged = result.paymentId;
                setStage(t('charges.take.saving'));
                paid(
                    await post<PaidResult>(started.complete_url, {
                        payment_id: charged,
                    }),
                );
            } catch (e) {
                const lost: Checking = {
                    status: 'checking',
                    check_url: started.check_url,
                    amount: started.amount,
                    currency: started.currency,
                };
                key.current = null;
                // Charged, but our server did not hear it: it is found at Square.
                if (charged !== null) {
                    setChecking(lost);

                    return;
                }
                const info = readerError(e);
                setErrorDetails(readerErrorText(info));
                const unsure = await reportFailure(started.fail_url, info);
                if (
                    unsure ||
                    (navigator.onLine === false &&
                        /NETWORK|TIME/i.test(info.code))
                ) {
                    setChecking(unsure ?? lost);

                    return;
                }
                setCardFailed(
                    cardErrorKey(info.code) === 'charges.take.declined'
                        ? 'declined'
                        : 'other',
                );
                failed(e);
            }
        });

    const sendLink = () =>
        once('link', async () => {
            let now = state;
            if (now.invoice_id === null) {
                key.current ??= uuid();
                const made = await post<{ state: PaymentState }>(
                    screen.urls.invoice,
                    { request_key: key.current, draft: draft?.() ?? {} },
                );
                key.current = null;
                now = made.state;
                setState(now);
                onStarted?.();
            }
            setLink(await post<SentLink>(now.link_url ?? '', {}));
        });

    const pay = {
        cash: () => {
            // The part on top, when it was changed.
            setCash({
                ...emptyCash,
                amount:
                    part === null
                        ? null
                        : fromMinor(thisPayment, state.currency),
            });
            setConfirm('cash');
        },
        transfer: () => setConfirm('bank_transfer'),
    };
    const openSplit = () => {
        reset();
        setSplit(true);
        setPart((current) => current ?? '');
    };
    const setAmount = useCallback(
        (minor: number) => setPart(fromMinor(minor, state.currency)),
        [state.currency],
    );
    const half = Math.ceil(state.left / 2);
    const disabled = busy !== null || tooMuch || thisPayment <= 0;
    const cardButton = (by: CardDevice, main: boolean) => (
        <Button
            key={by}
            size="lg"
            variant={main ? 'default' : 'outline'}
            className={cn('min-h-16 text-lg', main && 'da-fab-glow')}
            loading={busy === 'card_reader' && device === by}
            disabled={disabled}
            onClick={() => void byCard(by)}
            data-test={by === 'phone' ? 'charge-phone' : 'charge-reader'}
        >
            {by === 'phone' ? <Nfc /> : <CreditCard />}
            {t(`charges.device.${by}`)}
        </Button>
    );
    const later = (
        <Button
            type="button"
            variant="outline"
            size="lg"
            onClick={() => onLater(state, last)}
            data-test="finish-later"
        >
            {t('charges.split.later')}
        </Button>
    );
    const linkDialog = (
        <PaymentLinkDialog
            link={link}
            onClose={() => {
                setLink(null);
                onLater(state, last);
            }}
        />
    );

    if (checking) {
        return (
            <div className="grid gap-4" data-test="take-payment">
                <PaymentTotals state={state} />
                <div
                    className="da-card grid justify-items-center gap-3 rounded-[18px] p-6 text-center"
                    role="status"
                    data-test="payment-checking"
                >
                    <Loader2 className="size-10 animate-spin text-link" />
                    <p className="text-xl font-bold">
                        {t('charges.checking.title')}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {online
                            ? t('charges.checking.hint', {
                                  amount: money(checking.amount),
                              })
                            : t('charges.checking.offline')}
                    </p>
                </div>
                {later}
            </div>
        );
    }

    if (between) {
        return (
            <div className="grid gap-4" data-test="take-payment">
                <PaymentTotals state={state} />
                <div
                    className="da-card grid gap-4 rounded-[18px] p-5 text-center"
                    data-test="payment-between"
                >
                    <p className="text-xl font-bold" data-test="part-paid">
                        {t('charges.split.part_paid', {
                            paid: state.paid_formatted,
                            left: state.left_formatted,
                        })}
                    </p>
                    <Button
                        size="lg"
                        className="da-fab-glow min-h-16 text-lg"
                        onClick={() => {
                            setBetween(false);
                            setNotice(null);
                        }}
                        data-test="next-payment"
                    >
                        {t('charges.split.next', {
                            amount: state.left_formatted,
                        })}
                    </Button>
                    {later}
                </div>
            </div>
        );
    }

    return (
        <div className="grid gap-4" data-test="take-payment">
            <PaymentTotals state={state} />
            <div className="da-card grid gap-2 rounded-[18px] p-5 text-center">
                <p className="text-sm text-muted-foreground">
                    {t(
                        split
                            ? 'charges.split.this_payment'
                            : 'charges.take.due',
                    )}
                </p>
                <p
                    className="text-4xl font-bold tracking-tight tabular-nums"
                    data-test="take-payment-amount"
                >
                    {money(thisPayment)}
                </p>
                <p className="text-xs text-muted-foreground">
                    {state.currency}
                </p>
                {split ? (
                    <div className="grid gap-3" data-test="split-amounts">
                        <div className="flex flex-wrap justify-center gap-2">
                            {[
                                {
                                    id: 'half',
                                    label: t('charges.split.half'),
                                    minor: half,
                                },
                                ...QUICK_PARTS.map((units) => ({
                                    id: String(units),
                                    label: wholeMoney(money(units * factor)),
                                    minor: units * factor,
                                })),
                            ].map((quick) => (
                                <button
                                    key={quick.id}
                                    type="button"
                                    disabled={quick.minor > state.left}
                                    aria-pressed={thisPayment === quick.minor}
                                    onClick={() => setAmount(quick.minor)}
                                    className="da-chip da-press min-h-12 min-w-20 rounded-xl px-4 font-semibold disabled:opacity-40"
                                    data-test={`split-${quick.id}`}
                                >
                                    {quick.label}
                                </button>
                            ))}
                        </div>
                        <Input
                            type="text"
                            inputMode="decimal"
                            value={part ?? ''}
                            placeholder={fromMinor(state.left, state.currency)}
                            aria-label={t('charges.split.this_payment')}
                            aria-invalid={tooMuch}
                            onChange={(e) =>
                                setPart(e.target.value.replace(/[^0-9.,]/g, ''))
                            }
                            className="h-14 text-center text-2xl font-bold"
                            data-test="split-amount"
                        />
                        {tooMuch && (
                            <p
                                className="text-sm font-semibold text-danger"
                                role="alert"
                                data-test="split-too-much"
                            >
                                {t('charges.split.too_much', {
                                    amount: state.left_formatted,
                                })}
                            </p>
                        )}
                        <button
                            type="button"
                            className="min-h-10 text-sm font-medium text-link"
                            onClick={() => {
                                setSplit(false);
                                setPart(null);
                            }}
                            data-test="split-whole"
                        >
                            {t('charges.split.whole')}
                        </button>
                    </div>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy !== null}
                        onClick={openSplit}
                        data-test="split-payment"
                    >
                        <Split /> {t('charges.split.action')}
                    </Button>
                )}
            </div>

            {notice && (
                <p
                    className="rounded-2xl bg-sky-50 p-3 text-sm text-sky-900"
                    role="status"
                    data-test="payment-notice"
                >
                    {t(notice)}
                </p>
            )}

            {(error || phoneCheck) && (
                <div
                    role="alert"
                    className="grid gap-3 rounded-2xl border border-red-300 bg-red-50 p-3 text-sm text-red-900"
                    data-test="take-payment-error"
                >
                    {cardFailed === 'declined' ? (
                        <p
                            className="text-base font-bold"
                            data-test="card-declined"
                        >
                            {t('charges.declined.title', { amount: tapLimit })}
                        </p>
                    ) : (
                        error && <p>{error}</p>
                    )}
                    {phoneCheck && (
                        <>
                            <PhoneReasonText check={phoneCheck} />
                            <p>{t('charges.device.other_ways')}</p>
                        </>
                    )}
                    {cardFailed && (
                        <div
                            className="grid grid-cols-2 gap-2"
                            data-test="declined-actions"
                        >
                            <Button
                                variant="outline"
                                onClick={openSplit}
                                data-test="declined-split"
                            >
                                <Split /> {t('charges.split.action')}
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() => void byCard(device)}
                                data-test="declined-again"
                            >
                                <RotateCcw /> {t('charges.declined.another')}
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() => void byCard('reader')}
                                data-test="declined-reader"
                            >
                                <CreditCard /> {t('charges.device.reader')}
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() => void sendLink()}
                                data-test="declined-link"
                            >
                                <QrCode /> {t('charges.declined.link')}
                            </Button>
                            <Button
                                variant="outline"
                                className={
                                    screen.methods.cash ? '' : 'col-span-2'
                                }
                                onClick={pay.transfer}
                                data-test="declined-transfer"
                            >
                                <Landmark /> {screen.methods.e_transfer_label}
                            </Button>
                            {screen.methods.cash && (
                                <Button
                                    variant="outline"
                                    onClick={pay.cash}
                                    data-test="declined-cash"
                                >
                                    <Banknote /> {t('charges.take.cash')}
                                </Button>
                            )}
                        </div>
                    )}
                    {errorDetails && (
                        <pre
                            className="overflow-x-auto rounded-xl bg-white/80 p-2 font-mono text-xs break-words whitespace-pre-wrap select-text"
                            data-test="take-payment-error-details"
                        >
                            {errorDetails}
                        </pre>
                    )}
                </div>
            )}

            {stage && (
                <p
                    className="text-center text-sm font-medium text-navy"
                    aria-live="polite"
                    data-test="take-payment-stage"
                >
                    {stage}
                </p>
            )}

            {native &&
                takes &&
                (screen.reader.connected ? (
                    <div className="grid gap-2">
                        {(paired
                            ? (['reader', 'phone'] as const)
                            : (['phone', 'reader'] as const)
                        ).map((by, index) => cardButton(by, index === 0))}
                        {busy === 'card_reader' && (
                            <Button
                                variant="outline"
                                onClick={() =>
                                    void SquareReader.cancelPayment().catch(
                                        () => {},
                                    )
                                }
                                data-test="charge-reader-cancel"
                            >
                                {t('charges.take.cancel')}
                            </Button>
                        )}
                        {!online && (
                            <p
                                className="flex items-center justify-center gap-2 text-sm font-medium text-red-700"
                                data-test="charge-reader-offline"
                            >
                                <WifiOff className="size-4" />
                                {t('charges.take.offline')}
                            </p>
                        )}
                    </div>
                ) : (
                    <p className="rounded-2xl bg-white/70 p-3 text-sm text-muted-foreground">
                        {t('charges.take.reader_not_connected')}
                    </p>
                ))}

            <div className="grid grid-cols-2 gap-3">
                {screen.methods.cash && (
                    <Button
                        variant="outline"
                        size="lg"
                        loading={busy === 'cash'}
                        disabled={disabled}
                        onClick={pay.cash}
                        data-test="charge-cash"
                    >
                        <Banknote /> {t('charges.take.cash')}
                    </Button>
                )}
                <Button
                    variant="outline"
                    size="lg"
                    className={screen.methods.cash ? '' : 'col-span-2'}
                    loading={busy === 'bank_transfer'}
                    disabled={disabled}
                    onClick={pay.transfer}
                    data-test="charge-transfer"
                >
                    <Landmark /> {screen.methods.e_transfer_label}
                </Button>
                {screen.reader.connected && (
                    <Button
                        variant="outline"
                        size="lg"
                        className="col-span-2"
                        loading={busy === 'link'}
                        disabled={busy !== null}
                        onClick={() => void sendLink()}
                        data-test="charge-link"
                    >
                        <QrCode /> {t('charges.declined.link')} ·{' '}
                        {state.left_formatted}
                    </Button>
                )}
            </div>

            {!native &&
                (takes && isAndroidBrowser() ? (
                    <InstallAppButton />
                ) : (
                    <p
                        className="text-center text-xs text-muted-foreground"
                        data-test="card-android-only"
                    >
                        {takes ? (
                            <Link
                                href={screen.urls.android}
                                className="underline"
                            >
                                {t('charges.take.android_only')}
                            </Link>
                        ) : (
                            t('charges.take.android_only')
                        )}
                    </p>
                ))}

            {linkDialog}

            <ConfirmDialog
                open={disconnect}
                onOpenChange={setDisconnect}
                title={t('charges.device.disconnect_title')}
                description={t('charges.device.disconnect_hint')}
                confirmLabel={t('charges.device.continue')}
                onConfirm={() => {
                    setDisconnect(false);
                    void byCard('phone', true);
                }}
            />

            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(show) => !show && setConfirm(null)}
                title={
                    confirm === 'cash'
                        ? t('charges.take.paid_cash')
                        : t('charges.take.confirm_transfer', {
                              amount: money(thisPayment),
                              method: screen.methods.e_transfer_label,
                          })
                }
                confirmLabel={
                    confirm === 'cash'
                        ? t('charges.take.cash')
                        : screen.methods.e_transfer_label
                }
                onConfirm={() => {
                    const method = confirm;
                    setConfirm(null);
                    if (method) void byHand(method);
                }}
            >
                {confirm === 'cash' && (
                    <CashFields
                        idPrefix="take"
                        setup={screen.cash}
                        value={cash}
                        onChange={setCash}
                        currency={state.currency}
                        balance={state.left}
                    />
                )}
            </ConfirmDialog>
        </div>
    );
}

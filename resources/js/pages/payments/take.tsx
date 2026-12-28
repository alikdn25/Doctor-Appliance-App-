import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    ChargeReport,
    emptyChargeReport,
    saveChargeReport,
} from '@/components/payments/charge-report';
import type {
    ChargeJobPhoto,
    ChargeReportValue,
} from '@/components/payments/charge-report';
import type { PaymentState } from '@/components/payments/payment-state';
import { TakePayment } from '@/components/payments/take-payment';
import type {
    ChargeScreen,
    Checking,
    PaidResult,
} from '@/components/payments/take-payment';
import { ScreenHeader } from '@/components/screen-header';
import { useTrans } from '@/lib/i18n';
import { report as paymentReport } from '@/routes/payments';

type Props = ChargeScreen & {
    state: PaymentState;
    checking: Checking | null;
    invoice: {
        id: number;
        number: string;
        customer: string | null;
        balance: number;
        balance_input: string;
        balance_formatted: string;
        currency: string;
        url: string;
        /** The job's photos for "+ Add report"; null for an invoice without a job. */
        job_photos: ChargeJobPhoto[] | null;
    };
};

/**
 * Take payment for an invoice (from the invoice, the job page or after a quick invoice): Total, Paid and Left to pay,
 * the whole or a part, and every way of payment (December 29 task).
 */
export default function TakePaymentPage(props: Props) {
    const t = useTrans();
    const { invoice } = props;
    const { url } = usePage();
    const [report, setReport] = useState<ChargeReportValue>(emptyChargeReport);
    // "+ Add report": saved on the invoice after the payment, then the Paid screen (or back to the invoice).
    const leave = (paid: PaidResult, to = paid.paid_url) => {
        void saveChargeReport(
            paymentReport(paid.payment_id).url,
            report,
        ).finally(() => router.visit(to));
    };

    return (
        <>
            <Head title={t('charges.take.title')} />
            <ScreenHeader
                title={t('charges.take.title')}
                subtitle={[
                    t('charges.take.invoice', { number: invoice.number }),
                    invoice.customer,
                ]
                    .filter(Boolean)
                    .join(' · ')}
                back={invoice.url}
            />
            <div className="mx-auto w-full max-w-md p-4 pb-24 sm:p-6">
                {/* "+ Add report" before the money is taken (December 3 task). */}
                {invoice.job_photos !== null && (
                    <div className="mb-4">
                        <ChargeReport
                            value={report}
                            onChange={setReport}
                            jobPhotos={invoice.job_photos}
                        />
                    </div>
                )}
                <TakePayment
                    screen={props}
                    state={props.state}
                    checking={props.checking}
                    afterPart={/[?&]part=1/.test(url)}
                    onPaid={(paid) => leave(paid)}
                    onLater={(state, last) =>
                        last
                            ? leave(last, state.url ?? invoice.url)
                            : router.visit(state.url ?? invoice.url)
                    }
                />

                <Link
                    href={`${invoice.url}?pay=1`}
                    className="mt-6 block text-center text-sm text-link"
                    data-test="take-payment-other"
                >
                    {t('charges.take.other_ways')}
                </Link>
            </div>
        </>
    );
}

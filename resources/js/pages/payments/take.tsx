import { Head, Link, router } from '@inertiajs/react';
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
import { TakePayment } from '@/components/payments/take-payment';
import type { ChargeScreen } from '@/components/payments/take-payment';
import { ScreenHeader } from '@/components/screen-header';
import { useTrans } from '@/lib/i18n';
import { report as paymentReport } from '@/routes/payments';

type Props = ChargeScreen & {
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
 * Take payment for an invoice (from the invoice, the job page or after a quick invoice): the balance on top, which
 * can be changed for a partial payment, then Charge reader / Cash / E-transfer.
 */
export default function TakePaymentPage(props: Props) {
    const t = useTrans();
    const { invoice } = props;
    const [report, setReport] = useState<ChargeReportValue>(emptyChargeReport);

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
                    amount={invoice.balance_input}
                    amountLabel={invoice.balance_formatted}
                    balance={invoice.balance}
                    editable
                    payload={(method, amount) => ({
                        method,
                        invoice_id: invoice.id,
                        amount,
                    })}
                    onPaid={(paid) => {
                        // "+ Add report": saved on the invoice after the payment, then the Paid screen.
                        void saveChargeReport(
                            paymentReport(paid.payment_id).url,
                            report,
                        ).finally(() => router.visit(paid.paid_url));
                    }}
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

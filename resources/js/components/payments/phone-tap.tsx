import { Link } from '@inertiajs/react';
import { Nfc, RotateCcw, Settings2, Smartphone } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useTakesPayments } from '@/components/payments/payment-state';
import {
    checkPhone,
    hasCardReader,
    isAndroidBrowser,
    SquareReader,
} from '@/lib/card-reader';
import type { PhoneCheck } from '@/lib/card-reader';
import { useTrans } from '@/lib/i18n';

/** The reason in plain words, with "Open NFC settings" when that is all that is missing. */
export function PhoneReasonText({ check }: { check: PhoneCheck }) {
    const t = useTrans();
    if (!check.reason) return null;

    return (
        <div className="grid gap-2 text-sm" data-test="phone-reason">
            <p>
                {t(`charges.device.reasons.${check.reason}`, {
                    version: check.version ?? '',
                    error: check.error ?? '',
                })}
            </p>
            {check.reason === 'nfc_off' && (
                <Button
                    type="button"
                    variant="outline"
                    className="w-full"
                    onClick={() =>
                        void SquareReader.openNfcSettings().catch(() => {})
                    }
                    data-test="open-nfc-settings"
                >
                    <Settings2 /> {t('charges.device.nfc_settings')}
                </Button>
            )}
        </div>
    );
}

/** "Tap on this phone: Ready / Not available" with the reason and "Check again" (Settings → Payments, Android app). */
export function PhoneTapStatus({ sessionUrl }: { sessionUrl: string }) {
    const t = useTrans();
    const native = hasCardReader();
    const [check, setCheck] = useState<PhoneCheck | null>(null);
    const [busy, setBusy] = useState(false);
    const run = useCallback(() => {
        setBusy(true);
        void checkPhone(sessionUrl, { waitMs: 8000 })
            .then(setCheck)
            .finally(() => setBusy(false));
    }, [sessionUrl]);

    useEffect(() => {
        if (native) run();
    }, [native, run]);

    if (!native) return null;

    return (
        <div
            className="da-card grid gap-2 rounded-[18px] p-4"
            data-test="phone-tap-status"
        >
            <p className="flex flex-wrap items-center gap-2 font-semibold">
                <Nfc className="size-5 text-link" />
                {t('charges.device.title')}:{' '}
                <span
                    className={
                        busy || !check
                            ? 'text-muted-foreground'
                            : check.ready
                              ? 'text-green-700'
                              : 'text-danger'
                    }
                    data-test="phone-tap-state"
                >
                    {busy || !check
                        ? t('charges.device.checking')
                        : t(
                              check.ready
                                  ? 'charges.device.ready'
                                  : 'charges.device.not_available',
                          )}
                </span>
            </p>
            {!busy && check && <PhoneReasonText check={check} />}
            <Button
                type="button"
                variant="outline"
                loading={busy}
                onClick={run}
                data-test="phone-check-again"
            >
                <RotateCcw /> {t('charges.device.check_again')}
            </Button>
        </div>
    );
}

/** In a browser on an Android phone: cards are taken in the app. */
export function InstallAppButton() {
    const t = useTrans();
    const takes = useTakesPayments();
    if (!takes || !isAndroidBrowser()) return null;

    return (
        <Button
            asChild
            variant="outline"
            size="lg"
            className="w-full"
            data-test="install-app"
        >
            <Link href="/android">
                <Smartphone /> {t('charges.install')}
            </Link>
        </Button>
    );
}

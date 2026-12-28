import { Head } from '@inertiajs/react';
import {
    CheckCircle2,
    CircleDashed,
    Download,
    RotateCcw,
    Smartphone,
    XCircle,
} from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { PhoneReasonText } from '@/components/payments/phone-tap';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { checkPhone, hasCardReader, SquareReader } from '@/lib/card-reader';
import type { PhoneCheck, PhoneReadiness } from '@/lib/card-reader';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { downloadAndroidRelease, hasAppShell } from '@/lib/native-shell';

type Props = {
    release: {
        version_code: number;
        version_name: string | null;
        built_at: string | null;
        commit: string | null;
        size: number;
        url: string;
    } | null;
    reader_session_url: string;
};

/** App installed · NFC on · Phone ready: what this phone still needs to take cards by a tap. */
function PhoneChecks({ sessionUrl }: { sessionUrl: string }) {
    const t = useTrans();
    const app = hasCardReader();
    const [nfc, setNfc] = useState<PhoneReadiness['nfc'] | null>(null);
    const [check, setCheck] = useState<PhoneCheck | null>(null);
    const [busy, setBusy] = useState(false);
    const run = useCallback(() => {
        if (!app) return;
        setBusy(true);
        void Promise.all([
            SquareReader.phoneReadiness()
                .then((state) => setNfc(state.nfc))
                .catch(() => setNfc('unknown')),
            checkPhone(sessionUrl, { waitMs: 8000 }).then(setCheck),
        ]).finally(() => setBusy(false));
    }, [app, sessionUrl]);

    useEffect(run, [run]);

    const row = (id: string, ok: boolean | null, label: string) => (
        <li
            className="flex items-center gap-3 py-2 text-sm font-medium"
            data-test={`android-check-${id}`}
            data-ok={ok === null ? 'unknown' : String(ok)}
        >
            {ok === null ? (
                <CircleDashed className="size-6 shrink-0 text-muted-foreground" />
            ) : ok ? (
                <CheckCircle2 className="size-6 shrink-0 text-green-700" />
            ) : (
                <XCircle className="size-6 shrink-0 text-danger" />
            )}
            {label}
        </li>
    );

    return (
        <div
            className="da-card grid gap-2 rounded-[18px] p-5"
            data-test="android-checks"
        >
            <p className="font-semibold">{t('android.checks.title')}</p>
            <ul className="divide-y">
                {row('app', app, t('android.checks.app'))}
                {row(
                    'nfc',
                    nfc === null || nfc === 'unknown' ? null : nfc === 'on',
                    t('android.checks.nfc'),
                )}
                {row(
                    'phone',
                    check === null || busy ? null : check.ready,
                    t('android.checks.phone'),
                )}
            </ul>
            {!app && (
                <p className="text-sm text-muted-foreground">
                    {t('android.checks.open_in_app')}
                </p>
            )}
            {!busy && check && <PhoneReasonText check={check} />}
            {app && (
                <Button
                    variant="outline"
                    loading={busy}
                    onClick={run}
                    data-test="android-check-again"
                >
                    <RotateCcw /> {t('charges.device.check_again')}
                </Button>
            )}
        </div>
    );
}

/**
 * The Android app's download page (owner's tasks of November 22 and December 29; Owner, Admin and
 * Technician): version, build date, Download and how to
 * install it on a phone. Every merge into main builds a new APK (GitHub Actions → android).
 */
export default function AndroidPage({ release, reader_session_url }: Props) {
    const t = useTrans();
    const time = useCompanyTime();
    const steps = [1, 2, 3, 4, 5].map((n) =>
        t(`android.install_steps.step_${n}`),
    );

    return (
        <>
            <Head title={t('android.title')} />
            <ScreenHeader title={t('android.title')} />
            <div className="mx-auto grid w-full max-w-md gap-4 p-4 pb-24 sm:p-6">
                <div
                    className="da-card grid gap-3 rounded-[18px] p-5 text-center"
                    data-test="android-release"
                >
                    <Smartphone className="mx-auto size-10 text-link" />
                    <p className="text-sm text-muted-foreground">
                        {t('android.subtitle')}
                    </p>
                    {release ? (
                        <>
                            <p
                                className="text-2xl font-bold tracking-tight"
                                data-test="android-version"
                            >
                                {t('android.version', {
                                    version:
                                        release.version_name ??
                                        String(release.version_code),
                                })}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {[
                                    release.built_at
                                        ? t('android.built', {
                                              date: time.dateTime(
                                                  release.built_at,
                                              ),
                                          })
                                        : null,
                                    t('android.size', {
                                        size: (
                                            release.size /
                                            1024 /
                                            1024
                                        ).toFixed(1),
                                    }),
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                            {hasAppShell() ? (
                                <Button
                                    size="lg"
                                    className="da-fab-glow min-h-14 text-lg"
                                    onClick={() =>
                                        downloadAndroidRelease(release.url)
                                    }
                                    data-test="android-download"
                                >
                                    <Download /> {t('android.download')}
                                </Button>
                            ) : (
                                <Button
                                    size="lg"
                                    className="da-fab-glow min-h-14 text-lg"
                                    asChild
                                >
                                    <a
                                        href={release.url}
                                        download="doctor-appliance.apk"
                                        data-test="android-download"
                                    >
                                        <Download /> {t('android.download')}
                                    </a>
                                </Button>
                            )}
                        </>
                    ) : (
                        <p
                            className="text-sm text-muted-foreground"
                            data-test="android-none"
                        >
                            {t('android.none')}
                        </p>
                    )}
                </div>

                <PhoneChecks sessionUrl={reader_session_url} />

                <div className="da-card grid gap-2 rounded-[18px] p-5">
                    <p className="font-semibold">
                        {t('android.install_title')}
                    </p>
                    <ol className="grid list-decimal gap-1 pl-5 text-sm text-muted-foreground">
                        {steps.map((step) => (
                            <li key={step}>{step}</li>
                        ))}
                    </ol>
                </div>
            </div>
        </>
    );
}

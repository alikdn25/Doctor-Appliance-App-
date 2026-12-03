import { Camera, FileText, ImagePlus, X } from 'lucide-react';
import { useEffect, useMemo } from 'react';
import { MicButton } from '@/components/ui/mic-button';
import { Textarea } from '@/components/ui/textarea';
import { xsrfToken } from '@/lib/http';
import { useTrans } from '@/lib/i18n';

export type ChargeReportValue = {
    open: boolean;
    text: string;
    photos: File[];
};

export const emptyChargeReport: ChargeReportValue = {
    open: false,
    text: '',
    photos: [],
};

export function chargeReportFilled(report: ChargeReportValue): boolean {
    return report.text.trim() !== '' || report.photos.length > 0;
}

/**
 * Saves the report on the paid invoice (POST payments/{id}/report). A failure never blocks the Paid screen.
 */
export async function saveChargeReport(
    url: string,
    report: ChargeReportValue,
): Promise<void> {
    if (!chargeReportFilled(report)) return;
    const body = new FormData();
    body.append('text', report.text);
    report.photos.forEach((file) => body.append('photos[]', file));
    try {
        await fetch(url, {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
        });
    } catch {
        // The payment is recorded; the report can still be added on the invoice.
    }
}

/**
 * "+ Add report" on Charge reader / New charge (December 3 task): text with the microphone (RU | EN) and photos from
 * the camera or the gallery. Saved on the invoice after the payment and included in the receipt PDF.
 */
export function ChargeReport({
    value,
    onChange,
}: {
    value: ChargeReportValue;
    onChange: (value: ChargeReportValue) => void;
}) {
    const t = useTrans();
    const previews = useMemo(
        () => value.photos.map((file) => URL.createObjectURL(file)),
        [value.photos],
    );
    useEffect(
        () => () => previews.forEach((url) => URL.revokeObjectURL(url)),
        [previews],
    );

    if (!value.open) {
        return (
            <button
                type="button"
                className="flex min-h-12 w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-primary/40 bg-primary/5 text-base font-semibold text-primary active:translate-y-0.5"
                onClick={() => onChange({ ...value, open: true })}
                data-test="charge-add-report"
            >
                <FileText className="size-5" /> {t('charges.report.add')}
            </button>
        );
    }

    const addFiles = (files: FileList | null) => {
        if (!files || files.length === 0) return;
        onChange({
            ...value,
            photos: [...value.photos, ...Array.from(files)].slice(0, 20),
        });
    };

    return (
        <div
            className="da-card grid gap-3 rounded-[18px] p-4"
            data-test="charge-report"
        >
            <div className="flex items-center justify-between">
                <span className="font-semibold">
                    {t('charges.report.title')}
                </span>
                <button
                    type="button"
                    className="flex size-11 items-center justify-center rounded-full text-muted-foreground"
                    aria-label={t('charges.report.remove')}
                    onClick={() => onChange(emptyChargeReport)}
                >
                    <X className="size-5" />
                </button>
            </div>
            <div className="flex items-start gap-2">
                <Textarea
                    value={value.text}
                    onChange={(e) =>
                        onChange({ ...value, text: e.target.value })
                    }
                    placeholder={t('charges.report.placeholder')}
                    rows={3}
                    className="flex-1"
                    data-test="charge-report-text"
                />
                <MicButton
                    value={value.text}
                    onChange={(text) => onChange({ ...value, text })}
                />
            </div>
            {previews.length > 0 && (
                <div className="grid grid-cols-4 gap-2">
                    {previews.map((url, index) => (
                        <div key={url} className="relative">
                            <img
                                src={url}
                                alt=""
                                className="aspect-square w-full rounded-lg object-cover"
                            />
                            <button
                                type="button"
                                className="absolute -top-1 -right-1 flex size-7 items-center justify-center rounded-full bg-background shadow"
                                aria-label={t('charges.report.remove_photo')}
                                onClick={() =>
                                    onChange({
                                        ...value,
                                        photos: value.photos.filter(
                                            (_, i) => i !== index,
                                        ),
                                    })
                                }
                            >
                                <X className="size-4" />
                            </button>
                        </div>
                    ))}
                </div>
            )}
            <div className="grid grid-cols-2 gap-2">
                <label className="da-press flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl border text-sm font-medium">
                    <Camera className="size-5" /> {t('charges.report.camera')}
                    <input
                        type="file"
                        accept="image/*"
                        capture="environment"
                        className="sr-only"
                        onChange={(e) => {
                            addFiles(e.target.files);
                            e.target.value = '';
                        }}
                    />
                </label>
                <label className="da-press flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl border text-sm font-medium">
                    <ImagePlus className="size-5" />{' '}
                    {t('charges.report.gallery')}
                    <input
                        type="file"
                        accept="image/*"
                        multiple
                        className="sr-only"
                        onChange={(e) => {
                            addFiles(e.target.files);
                            e.target.value = '';
                        }}
                        data-test="charge-report-gallery"
                    />
                </label>
            </div>
        </div>
    );
}

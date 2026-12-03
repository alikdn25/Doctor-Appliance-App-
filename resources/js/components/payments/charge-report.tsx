import { Camera, Check, FileText, ImagePlus, X } from 'lucide-react';
import { useEffect, useMemo } from 'react';
import { Textarea } from '@/components/ui/textarea';
import { xsrfToken } from '@/lib/http';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type ChargeReportValue = {
    open: boolean;
    text: string;
    photos: File[];
    /** The job's photos ticked for the report. */
    jobPhotoIds: number[];
};

export type ChargeJobPhoto = { id: number; url: string };

export const emptyChargeReport: ChargeReportValue = {
    open: false,
    text: '',
    photos: [],
    jobPhotoIds: [],
};

export function chargeReportFilled(report: ChargeReportValue): boolean {
    return (
        report.text.trim() !== '' ||
        report.photos.length > 0 ||
        report.jobPhotoIds.length > 0
    );
}

/** The report as fields of a form sent with the lines (Invoice for …): report_text, report_photos[], … */
export function chargeReportFields(report: ChargeReportValue) {
    return chargeReportFilled(report)
        ? {
              report_text: report.text,
              report_photos: report.photos,
              report_job_photo_ids: report.jobPhotoIds,
          }
        : {};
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
    report.jobPhotoIds.forEach((id) =>
        body.append('job_photo_ids[]', String(id)),
    );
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
 * "+ Add report" on Charge reader, New charge, Invoice for … and Take payment (December 3 task): text with one
 * microphone (RU | EN), photos from the camera or the gallery, and the job's photos with ticks. Saved on the invoice
 * (new photos among the job's photos too) and included in the invoice and receipt PDFs.
 */
export function ChargeReport({
    value,
    onChange,
    jobPhotos = [],
}: {
    value: ChargeReportValue;
    onChange: (value: ChargeReportValue) => void;
    jobPhotos?: ChargeJobPhoto[];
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
            {/* One microphone and one RU | EN: the field's own. */}
            <Textarea
                value={value.text}
                onChange={(e) => onChange({ ...value, text: e.target.value })}
                placeholder={t('charges.report.placeholder')}
                rows={3}
                data-test="charge-report-text"
            />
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
            {jobPhotos.length > 0 && (
                <div className="space-y-2" data-test="charge-report-job-photos">
                    <p className="text-sm text-muted-foreground">
                        {t('service_reports.job_photos')}
                    </p>
                    <div className="grid grid-cols-4 gap-2">
                        {jobPhotos.map((photo) => {
                            const on = value.jobPhotoIds.includes(photo.id);

                            return (
                                <button
                                    key={photo.id}
                                    type="button"
                                    role="checkbox"
                                    aria-checked={on}
                                    aria-label={t('service_reports.job_photos')}
                                    onClick={() =>
                                        onChange({
                                            ...value,
                                            jobPhotoIds: on
                                                ? value.jobPhotoIds.filter(
                                                      (id) => id !== photo.id,
                                                  )
                                                : [
                                                      ...value.jobPhotoIds,
                                                      photo.id,
                                                  ],
                                        })
                                    }
                                    className={cn(
                                        'relative aspect-square overflow-hidden rounded-lg border-2',
                                        on
                                            ? 'border-primary'
                                            : 'border-transparent',
                                    )}
                                    data-test="charge-report-job-photo"
                                >
                                    <img
                                        src={photo.url}
                                        alt=""
                                        loading="lazy"
                                        className="size-full object-cover"
                                    />
                                    <span
                                        className={cn(
                                            'absolute top-1 right-1 inline-flex size-6 items-center justify-center rounded-full border-2 border-white',
                                            on
                                                ? 'bg-primary text-primary-foreground'
                                                : 'bg-black/30',
                                        )}
                                    >
                                        {on && <Check className="size-4" />}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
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

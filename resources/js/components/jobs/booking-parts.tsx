import { Package, Plus, Trash2, X } from 'lucide-react';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

export type BookingPart = {
    /** A part already on the job (edit form). */
    id?: number;
    name: string;
    part_number: string;
    supplier: string;
};

export const emptyBookingPart = (): BookingPart => ({
    name: '',
    part_number: '',
    supplier: '',
});

/**
 * "+ Add part" in the booking form (December 3 task): name, part number and supplier, several allowed. Saved on the
 * job and listed under Parts → To order.
 */
export function BookingParts({
    value,
    onChange,
    highlighted = false,
    needParts,
    onNeedPartsChange,
}: {
    value: BookingPart[];
    onChange: (value: BookingPart[]) => void;
    highlighted?: boolean;
    /**
     * "Part needed" (December 8 task): the job is saved as Need to order parts. Shown before saving and can be taken
     * off; adding a part turns it on. Left out on the edit form.
     */
    needParts?: boolean;
    onNeedPartsChange?: (value: boolean) => void;
}) {
    const t = useTrans();
    const statusChip =
        onNeedPartsChange === undefined ? null : needParts ? (
            <div
                className="flex min-h-11 items-center gap-2 rounded-2xl bg-amber-100 px-3 text-sm font-semibold text-amber-900 dark:bg-amber-500/20 dark:text-amber-100"
                data-test="booking-need-parts"
            >
                <Package className="size-5 shrink-0" />
                <span className="flex-1">{t('jobs.parts_booking.status')}</span>
                <button
                    type="button"
                    className="flex size-11 shrink-0 items-center justify-center rounded-full"
                    aria-label={t('jobs.parts_booking.status_remove')}
                    onClick={() => onNeedPartsChange(false)}
                    data-test="booking-need-parts-remove"
                >
                    <X className="size-5" />
                </button>
            </div>
        ) : value.length > 0 ? (
            <button
                type="button"
                className="flex min-h-11 w-full items-center gap-2 rounded-2xl border px-3 text-sm font-semibold text-link"
                onClick={() => onNeedPartsChange(true)}
                data-test="booking-need-parts-add"
            >
                <Package className="size-5 shrink-0" />
                {t('jobs.parts_booking.status_add')}
            </button>
        ) : null;
    const set = (index: number, patch: Partial<BookingPart>) =>
        onChange(value.map((p, i) => (i === index ? { ...p, ...patch } : p)));

    return (
        <div
            className={
                highlighted
                    ? 'space-y-2 rounded-2xl ring-2 ring-amber-300'
                    : 'space-y-2'
            }
            data-test="booking-parts"
        >
            {statusChip}
            {value.map((part, index) => (
                <div
                    key={index}
                    className="da-card grid gap-2 rounded-[18px] p-3"
                    data-test="booking-part"
                >
                    <div className="flex items-center gap-2">
                        <Package className="size-5 shrink-0 text-muted-foreground" />
                        <Input
                            value={part.name}
                            placeholder={t('jobs.parts_booking.name')}
                            aria-label={t('jobs.parts_booking.name')}
                            onChange={(e) =>
                                set(index, { name: e.target.value })
                            }
                            className="flex-1"
                        />
                        <button
                            type="button"
                            className="flex size-11 shrink-0 items-center justify-center rounded-full text-danger"
                            aria-label={t('jobs.parts_booking.remove')}
                            onClick={() =>
                                onChange(value.filter((_, i) => i !== index))
                            }
                        >
                            <Trash2 className="size-5" />
                        </button>
                    </div>
                    <div className="grid grid-cols-2 gap-2">
                        <Input
                            value={part.part_number}
                            placeholder={t('jobs.parts_booking.part_number')}
                            aria-label={t('jobs.parts_booking.part_number')}
                            onChange={(e) =>
                                set(index, { part_number: e.target.value })
                            }
                        />
                        <Input
                            value={part.supplier}
                            placeholder={t('jobs.parts_booking.supplier')}
                            aria-label={t('jobs.parts_booking.supplier')}
                            onChange={(e) =>
                                set(index, { supplier: e.target.value })
                            }
                        />
                    </div>
                </div>
            ))}
            <button
                type="button"
                className="flex min-h-12 w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-primary/40 bg-primary/5 text-sm font-semibold text-link active:translate-y-0.5"
                onClick={() => {
                    onChange([...value, emptyBookingPart()]);
                    onNeedPartsChange?.(true);
                }}
                data-test="booking-add-part"
            >
                <Plus className="size-5" /> {t('jobs.parts_booking.add')}
            </button>
        </div>
    );
}

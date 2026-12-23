import { useForm } from '@inertiajs/react';
import { Star } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { currencySymbol } from '@/components/billing/money';
import type { ReviewReceived } from '@/components/cabinet/types';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { usePage } from '@inertiajs/react';
import { useCompanyTime } from '@/lib/datetime';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { reviewReceived } from '@/routes/jobs';
import { destroy } from '@/routes/jobs/review-received';

/**
 * "Review received" on a closed job (Owner only): date, bonus and note, nothing required; on a shared job who gets it
 * and how much.
 */
export function ReviewReceivedButton({
    jobId,
    review,
    className,
}: {
    jobId: number;
    review: ReviewReceived;
    className?: string;
}) {
    const t = useTrans();
    const [open, setOpen] = useState(false);
    const allPaid = review.people.every((person) => person.locked);

    return (
        <>
            <Button
                type="button"
                variant={review.received ? 'secondary' : 'outline'}
                className={cn('h-11', className)}
                disabled={allPaid}
                onClick={() => setOpen(true)}
                data-test="review-received"
            >
                <Star
                    className={cn(
                        'text-amber-500',
                        review.received && 'fill-amber-400',
                    )}
                    aria-hidden="true"
                />
                {t(
                    review.received && !allPaid
                        ? 'cabinet.review.change'
                        : 'cabinet.review.button',
                )}
            </Button>
            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="bottom"
                    className="mx-auto flex max-h-[85dvh] max-w-xl flex-col gap-3 overflow-y-auto rounded-t-3xl p-4 pb-[calc(1rem+env(safe-area-inset-bottom))]"
                    aria-describedby={undefined}
                    data-test="review-received-sheet"
                >
                    <SheetHeader className="p-0 pr-8">
                        <SheetTitle>{t('cabinet.review.button')}</SheetTitle>
                    </SheetHeader>
                    <ReviewForm
                        jobId={jobId}
                        review={review}
                        onDone={() => setOpen(false)}
                    />
                </SheetContent>
            </Sheet>
        </>
    );
}

function ReviewForm({
    jobId,
    review,
    onDone,
}: {
    jobId: number;
    review: ReviewReceived;
    onDone: () => void;
}) {
    const t = useTrans();
    const time = useCompanyTime();
    const { auth } = usePage().props;
    const symbol = currencySymbol(
        auth.company?.currency ?? 'USD',
        auth.company?.locale,
    );
    const shared = review.people.length > 1;
    const form = useForm({
        received_on:
            review.received_on ??
            (review.received ? '' : time.ymd(new Date().toISOString())),
        note: review.note ?? '',
        people: review.people.map((person) => ({
            ...person,
            // A new review: everyone of the job until the Owner takes somebody off.
            on: review.received ? person.received : true,
        })),
    });
    const change = (
        userId: number,
        next: Partial<{ on: boolean; amount: string }>,
    ) =>
        form.setData(
            'people',
            form.data.people.map((person) =>
                person.user_id === userId ? { ...person, ...next } : person,
            ),
        );

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            received_on: data.received_on === '' ? null : data.received_on,
            note: data.note.trim() === '' ? null : data.note,
            people: data.people
                .filter((person) => person.on)
                .map((person) => ({
                    user_id: person.user_id,
                    amount: person.amount === '' ? null : person.amount,
                })),
        }));
        form.put(reviewReceived(jobId).url, {
            preserveScroll: true,
            onSuccess: onDone,
        });
    };
    const amountError = Object.entries(form.errors).find(([key]) =>
        key.startsWith('people'),
    )?.[1];

    return (
        <form onSubmit={submit} className="grid gap-4">
            <FormField
                id="review-date"
                label={t('cabinet.review.date')}
                error={form.errors.received_on}
            >
                <Input
                    id="review-date"
                    type="date"
                    value={form.data.received_on}
                    onChange={(e) =>
                        form.setData('received_on', e.target.value)
                    }
                />
            </FormField>
            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">
                    {t(shared ? 'cabinet.review.who' : 'cabinet.review.bonus')}
                </legend>
                {form.data.people.map((person) => (
                    <div
                        key={person.user_id}
                        className="flex min-h-12 items-center gap-3"
                    >
                        {shared && (
                            <Checkbox
                                id={`review-${person.user_id}`}
                                className="size-6"
                                checked={person.on}
                                disabled={person.locked}
                                onCheckedChange={(on) =>
                                    change(person.user_id, { on: on === true })
                                }
                            />
                        )}
                        <label
                            htmlFor={
                                shared
                                    ? `review-${person.user_id}`
                                    : `review-amount-${person.user_id}`
                            }
                            className="min-w-0 flex-1 truncate text-sm font-medium"
                        >
                            {person.name}
                            {person.locked && (
                                <span className="block text-xs text-muted-foreground">
                                    {t('cabinet.review.locked')}
                                </span>
                            )}
                        </label>
                        <span className="text-sm text-muted-foreground">
                            {symbol}
                        </span>
                        <Input
                            id={`review-amount-${person.user_id}`}
                            inputMode="decimal"
                            className="w-28 text-right tabular-nums"
                            aria-label={`${t('cabinet.review.bonus')} · ${person.name}`}
                            value={person.amount}
                            disabled={person.locked || !person.on}
                            onChange={(e) =>
                                change(person.user_id, {
                                    amount: e.target.value,
                                })
                            }
                            data-test="review-bonus"
                        />
                    </div>
                ))}
                <InputError message={amountError} />
            </fieldset>
            <FormField
                id="review-note"
                label={t('cabinet.review.note')}
                error={form.errors.note}
            >
                <Textarea
                    id="review-note"
                    rows={2}
                    maxLength={2000}
                    value={form.data.note}
                    onChange={(e) => form.setData('note', e.target.value)}
                />
            </FormField>
            <div className="flex gap-2">
                {review.received && (
                    <Button
                        type="button"
                        variant="destructive"
                        disabled={form.processing}
                        onClick={() =>
                            form.delete(destroy(jobId).url, {
                                preserveScroll: true,
                                onSuccess: onDone,
                            })
                        }
                        data-test="review-remove"
                    >
                        {t('cabinet.review.remove')}
                    </Button>
                )}
                <Button
                    type="submit"
                    className="flex-1"
                    loading={form.processing}
                    data-test="review-save"
                >
                    {t('cabinet.review.save')}
                </Button>
            </div>
        </form>
    );
}

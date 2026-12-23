import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { percent as savePercent } from '@/routes/technicians';
import { apply } from '@/routes/technicians/percent';

/** "Share, %" of the technician with "Apply to all unpaid jobs"; without a percent the card asks to set it. */
export function SharePercent({
    member,
}: {
    member: { id: number; name: string; percent: string | null };
}) {
    const t = useTrans();
    const form = useForm({ percent: member.percent ?? '' });
    const [asking, setAsking] = useState(false);
    const [applying, setApplying] = useState(false);
    const changed = form.data.percent.trim() !== (member.percent ?? '');

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(savePercent(member.id).url, { preserveScroll: true });
    };

    return (
        <section
            className={cn(
                'da-card space-y-3 p-4',
                member.percent === null && 'ring-2 ring-amber-400',
            )}
            data-test="share-percent"
        >
            {member.percent === null && (
                <div data-test="set-share-hint">
                    <p className="font-semibold">{t('cabinet.percent.set')}</p>
                    <p className="text-sm text-muted-foreground">
                        {t('cabinet.percent.set_hint', { name: member.name })}
                    </p>
                </div>
            )}
            <form onSubmit={submit} className="space-y-2">
                <Label htmlFor="percent">{t('cabinet.percent.label')}</Label>
                <div className="flex items-center gap-2">
                    <Input
                        id="percent"
                        inputMode="decimal"
                        className="w-28 text-right tabular-nums"
                        value={form.data.percent}
                        onChange={(e) =>
                            form.setData('percent', e.target.value)
                        }
                        data-test="percent-input"
                    />
                    <Button
                        type="submit"
                        className="flex-1"
                        disabled={!changed}
                        loading={form.processing}
                        data-test="percent-save"
                    >
                        {t('cabinet.review.save')}
                    </Button>
                </div>
                <InputError message={form.errors.percent} />
                <p className="text-xs text-muted-foreground">
                    {t('cabinet.percent.hint')}
                </p>
            </form>
            {member.percent !== null && (
                <Button
                    type="button"
                    variant="outline"
                    className="w-full"
                    disabled={changed}
                    onClick={() => setAsking(true)}
                    data-test="percent-apply"
                >
                    {t('cabinet.percent.apply')}
                </Button>
            )}
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('cabinet.percent.apply_title', {
                    percent: member.percent,
                })}
                description={t('cabinet.percent.apply_text')}
                confirmLabel={t('cabinet.percent.apply')}
                processing={applying}
                onConfirm={() =>
                    router.post(
                        apply(member.id).url,
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => setApplying(true),
                            onFinish: () => {
                                setApplying(false);
                                setAsking(false);
                            },
                        },
                    )
                }
            />
        </section>
    );
}

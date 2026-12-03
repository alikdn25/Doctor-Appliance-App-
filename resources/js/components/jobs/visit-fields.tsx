import { usePage } from '@inertiajs/react';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import type { Assignable } from '@/components/jobs/types';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { TimeSelect, windowEnd } from '@/components/ui/time-select';
import { useTrans } from '@/lib/i18n';
import { withWindowDuration } from '@/lib/window-duration';

export type VisitFormValue = {
    date: string;
    start_time: string;
    end_time: string;
    estimated_duration_minutes: string;
    assignee_ids: number[];
    strict_arrival: boolean;
};

/**
 * Date, arrival window, duration and assigned people of a visit (job form and visit dialog).
 */
export function VisitFields({
    value,
    onChange,
    errors,
    errorPrefix = '',
    assignableUsers,
    hideTimes = false,
}: {
    value: VisitFormValue;
    onChange: (patch: Partial<VisitFormValue>) => void;
    errors: Record<string, string | undefined>;
    errorPrefix?: string;
    assignableUsers: Assignable[];
    /** The day and times are picked with chips above (job form "When"); only the rest is shown. */
    hideTimes?: boolean;
}) {
    const t = useTrans();
    // Working alone: every visit is the Owner's, there is nobody to choose.
    const worksAlone = usePage().props.auth.company?.works_alone ?? false;
    const err = (field: string) =>
        errors[`${errorPrefix}${field}`] ??
        Object.entries(errors).find(([k]) =>
            k.startsWith(`${errorPrefix}${field}.`),
        )?.[1];

    return (
        <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
            {!hideTimes && (
                <>
                    <FormField
                        id={`${errorPrefix}date`}
                        label={t('jobs.visit_fields.date')}
                        error={err('date')}
                        className="col-span-2 sm:col-span-1"
                    >
                        <Input
                            id={`${errorPrefix}date`}
                            type="date"
                            value={value.date}
                            onChange={(e) => onChange({ date: e.target.value })}
                        />
                    </FormField>
                    <FormField
                        id={`${errorPrefix}start_time`}
                        label={t('jobs.visit_fields.start_time')}
                        error={err('start_time')}
                    >
                        <TimeSelect
                            id={`${errorPrefix}start_time`}
                            value={value.start_time}
                            onChange={(start) =>
                                onChange(
                                    withWindowDuration(value, {
                                        start_time: start,
                                        end_time: windowEnd(start),
                                    }),
                                )
                            }
                        />
                    </FormField>
                    <FormField
                        id={`${errorPrefix}end_time`}
                        label={t('jobs.visit_fields.end_time')}
                        error={err('end_time')}
                    >
                        <TimeSelect
                            id={`${errorPrefix}end_time`}
                            value={value.end_time}
                            onChange={(end) =>
                                // Own time: the duration follows the window (8:00–10:00 → 120).
                                onChange(
                                    withWindowDuration(value, {
                                        end_time: end,
                                    }),
                                )
                            }
                        />
                    </FormField>
                </>
            )}
            <FormField
                id={`${errorPrefix}estimated_duration_minutes`}
                label={t('jobs.visit_fields.estimated_duration_minutes')}
                error={err('estimated_duration_minutes')}
                className="col-span-2 sm:col-span-1"
            >
                <Input
                    id={`${errorPrefix}estimated_duration_minutes`}
                    type="number"
                    inputMode="numeric"
                    min={5}
                    // Any length in 5-minute steps (60, 90, 45…): step 15 from min 5 refused round hours.
                    step={5}
                    value={value.estimated_duration_minutes}
                    onChange={(e) =>
                        onChange({
                            estimated_duration_minutes: e.target.value,
                        })
                    }
                />
            </FormField>
            <label className="col-span-2 flex min-h-11 items-start gap-3 rounded-md border px-3 py-2 text-sm sm:col-span-4">
                <Checkbox
                    className="mt-0.5"
                    checked={value.strict_arrival}
                    onCheckedChange={(c) =>
                        onChange({ strict_arrival: c === true })
                    }
                />
                <span>
                    <span className="font-medium">
                        {t('jobs.strict.label')}
                    </span>
                    <span className="block text-xs text-muted-foreground">
                        {t('jobs.strict.hint')}
                    </span>
                </span>
            </label>
            <fieldset
                className="col-span-2 space-y-2 sm:col-span-4"
                hidden={worksAlone}
            >
                <legend className="mb-2 text-sm font-medium">
                    {t('jobs.visit_fields.assignee_ids')}
                </legend>
                <div className="grid gap-2 sm:grid-cols-2">
                    {assignableUsers.map((u) => (
                        <label
                            key={u.id}
                            className="flex min-h-11 items-center gap-3 rounded-md border px-3 py-2 text-sm"
                        >
                            <Checkbox
                                checked={value.assignee_ids.includes(u.id)}
                                onCheckedChange={(c) =>
                                    onChange({
                                        assignee_ids:
                                            c === true
                                                ? [...value.assignee_ids, u.id]
                                                : value.assignee_ids.filter(
                                                      (id) => id !== u.id,
                                                  ),
                                    })
                                }
                            />
                            <span>
                                {u.name}
                                <span className="text-muted-foreground">
                                    {' · '}
                                    {u.role}
                                </span>
                            </span>
                        </label>
                    ))}
                </div>
                <InputError message={err('assignee_ids')} />
            </fieldset>
        </div>
    );
}

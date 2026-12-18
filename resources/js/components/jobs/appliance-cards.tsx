import { Plus, X } from 'lucide-react';
import {
    ApplianceImage,
    ApplianceTypePicker,
} from '@/components/appliance-image';
import { FormField } from '@/components/form-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
import type { Option } from '@/types';

/** One appliance of a booking with its own problem (sent as `appliances[]`). */
export type BookedAppliance = {
    /** Stable key for React and the per-card fields. */
    key: string;
    /** An appliance already at the address (editing a job), or null for a new one. */
    appliance_id: number | null;
    type: string;
    /** The appliance's name when the type is "Other". */
    name: string;
    manufacturer: string;
    model_number: string;
    serial_number: string;
    problem: string;
};

let counter = 0;
const nextKey = () => `appliance-${Date.now()}-${counter++}`;

export const newBookedAppliance = (
    type: string,
    patch: Partial<BookedAppliance> = {},
): BookedAppliance => ({
    key: nextKey(),
    appliance_id: null,
    type,
    name: '',
    manufacturer: '',
    model_number: '',
    serial_number: '',
    problem: '',
    ...patch,
});

/** What the server gets: the fields of each card, in the order they were picked. */
export const appliancesPayload = (appliances: BookedAppliance[]) =>
    appliances.map((a) => ({
        appliance_id: a.appliance_id,
        type: a.type,
        name: a.type === 'other' ? a.name.trim() || null : null,
        manufacturer: a.manufacturer.trim() || null,
        model_number: a.model_number.trim() || null,
        serial_number: a.serial_number.trim() || null,
        problem: a.problem.trim() || null,
    }));

/** "Dishwasher: loose. Dryer: check." — as the server writes the job's description. */
export const appliancesDescription = (
    appliances: BookedAppliance[],
    labelOf: (type: string) => string,
) =>
    appliances
        .map((a) => {
            const label =
                a.type === 'other' && a.name.trim() !== ''
                    ? a.name.trim()
                    : labelOf(a.type);
            const problem = a.problem.trim().replace(/[.\s]+$/, '');

            return problem === '' ? label : `${label}: ${problem}`;
        })
        .join('. ') + (appliances.length > 0 ? '.' : '');

/**
 * Several appliances in one booking (December 18 task): the tiles pick any number of appliances (a second tap takes a
 * tile off); under them every picked appliance gets its own card — name, Brand, Model number and Problem (several
 * lines, microphone RU | EN), in the order they were picked. "Other" asks for the appliance's name; two of the same
 * appliance: "+ Another {appliance}" on its card.
 */
export function ApplianceCards({
    options,
    value,
    onChange,
    label,
    compact = true,
    manufacturers = [],
    error,
    idPrefix = 'booking-appliance',
    highlight,
}: {
    options: Option[];
    value: BookedAppliance[];
    onChange: (value: BookedAppliance[]) => void;
    label: string;
    compact?: boolean;
    manufacturers?: string[];
    error?: string;
    idPrefix?: string;
    /** Marks a card's fields (filled by the AI) by appliance key. */
    highlight?: (key: string) => string | undefined;
}) {
    const t = useTrans();
    const labelOf = (type: string) =>
        options.find((o) => o.value === type)?.label ?? type;
    const picked = Array.from(new Set(value.map((a) => a.type)));

    const toggle = (type: string) =>
        onChange(
            picked.includes(type)
                ? value.filter((a) => a.type !== type)
                : [...value, newBookedAppliance(type)],
        );
    const update = (key: string, patch: Partial<BookedAppliance>) =>
        onChange(value.map((a) => (a.key === key ? { ...a, ...patch } : a)));
    const remove = (key: string) =>
        onChange(value.filter((a) => a.key !== key));
    const another = (appliance: BookedAppliance) => {
        const last = value.reduce(
            (index, a, i) => (a.type === appliance.type ? i : index),
            -1,
        );
        const copy = newBookedAppliance(appliance.type, {
            manufacturer: appliance.manufacturer,
        });
        onChange([...value.slice(0, last + 1), copy, ...value.slice(last + 1)]);
    };

    return (
        <div className="space-y-3" data-test="appliance-cards">
            <ApplianceTypePicker
                label={label}
                options={options}
                value=""
                values={picked}
                onChange={toggle}
                compact={compact}
            />
            <InputError message={error} />
            {manufacturers.length > 0 && (
                <datalist id={`${idPrefix}-brands`}>
                    {manufacturers.map((m) => (
                        <option key={m} value={m} />
                    ))}
                </datalist>
            )}
            {value.map((appliance, index) => {
                const id = `${idPrefix}-${index}`;
                const name = labelOf(appliance.type);

                return (
                    <section
                        key={appliance.key}
                        className={
                            highlight?.(appliance.key) ??
                            'da-card space-y-3 p-3'
                        }
                        data-test="appliance-card"
                    >
                        <div className="flex items-center gap-3">
                            <ApplianceImage
                                type={appliance.type}
                                className="size-11"
                            />
                            <h3 className="min-w-0 flex-1 truncate text-base font-semibold">
                                {appliance.type === 'other' &&
                                appliance.name.trim() !== ''
                                    ? appliance.name
                                    : name}
                            </h3>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="size-11 shrink-0"
                                aria-label={t('jobs.appliances_form.remove', {
                                    appliance: name,
                                })}
                                onClick={() => remove(appliance.key)}
                                data-test="appliance-card-remove"
                            >
                                <X />
                            </Button>
                        </div>
                        {appliance.type === 'other' && (
                            <FormField
                                id={`${id}-name`}
                                label={t('jobs.appliances_form.name')}
                            >
                                <Input
                                    id={`${id}-name`}
                                    value={appliance.name}
                                    placeholder={t(
                                        'jobs.appliances_form.name_hint',
                                    )}
                                    onChange={(e) =>
                                        update(appliance.key, {
                                            name: e.target.value,
                                        })
                                    }
                                    data-test="appliance-card-name"
                                />
                            </FormField>
                        )}
                        <div className="grid grid-cols-2 gap-2">
                            <FormField
                                id={`${id}-brand`}
                                label={t('appliances.fields.manufacturer')}
                            >
                                <Input
                                    id={`${id}-brand`}
                                    value={appliance.manufacturer}
                                    autoComplete="off"
                                    list={
                                        manufacturers.length > 0
                                            ? `${idPrefix}-brands`
                                            : undefined
                                    }
                                    onChange={(e) =>
                                        update(appliance.key, {
                                            manufacturer: e.target.value,
                                        })
                                    }
                                    data-test="appliance-card-brand"
                                />
                            </FormField>
                            <FormField
                                id={`${id}-model`}
                                label={t('appliances.fields.model_number')}
                            >
                                <Input
                                    id={`${id}-model`}
                                    value={appliance.model_number}
                                    autoComplete="off"
                                    autoCapitalize="characters"
                                    onChange={(e) =>
                                        update(appliance.key, {
                                            model_number: e.target.value,
                                        })
                                    }
                                    data-test="appliance-card-model"
                                />
                            </FormField>
                        </div>
                        {/* A serial number read from a photo or the message (rating plate). */}
                        {appliance.serial_number !== '' && (
                            <FormField
                                id={`${id}-serial`}
                                label={t('appliances.fields.serial_number')}
                            >
                                <Input
                                    id={`${id}-serial`}
                                    value={appliance.serial_number}
                                    autoComplete="off"
                                    autoCapitalize="characters"
                                    onChange={(e) =>
                                        update(appliance.key, {
                                            serial_number: e.target.value,
                                        })
                                    }
                                    data-test="appliance-card-serial"
                                />
                            </FormField>
                        )}
                        <FormField
                            id={`${id}-problem`}
                            label={t('jobs.appliances_form.problem')}
                        >
                            <Textarea
                                id={`${id}-problem`}
                                rows={2}
                                className="[field-sizing:content] min-h-16"
                                placeholder={t('jobs.quick.problem_hint')}
                                value={appliance.problem}
                                onChange={(e) =>
                                    update(appliance.key, {
                                        problem: e.target.value,
                                    })
                                }
                                data-test="appliance-card-problem"
                            />
                        </FormField>
                        <Button
                            type="button"
                            variant="outline"
                            className="min-h-11 w-full"
                            onClick={() => another(appliance)}
                            data-test="appliance-card-another"
                        >
                            <Plus />
                            {t('jobs.appliances_form.another', {
                                appliance:
                                    appliance.type === 'other' &&
                                    appliance.name.trim() !== ''
                                        ? appliance.name.trim()
                                        : name.toLowerCase(),
                            })}
                        </Button>
                    </section>
                );
            })}
        </div>
    );
}

import { useState } from 'react';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/lib/i18n';
import type { Option } from '@/types';

export type Length = { value: number; unit: string };

const PRESETS = [3, 12];

export const isPreset = (length: Length) =>
    length.unit === 'months' && PRESETS.includes(length.value);

/**
 * "3 months", "12 months" and "Custom" (December 28 task). Custom opens a number and its unit: days, weeks, months.
 */
export function WarrantyLength({
    label,
    value,
    units,
    onChange,
    testId,
}: {
    label: string;
    value: Length;
    units: Option[];
    onChange: (length: Length) => void;
    testId: string;
}) {
    const t = useTrans();
    const [custom, setCustom] = useState(false);
    const open = custom || !isPreset(value);
    const chip =
        'da-chip da-press inline-flex min-h-11 flex-1 items-center justify-center rounded-2xl px-2 text-sm font-semibold whitespace-nowrap';

    return (
        <div className="space-y-2" data-test={testId}>
            <p className="text-sm font-medium">{label}</p>
            <div role="radiogroup" aria-label={label} className="flex gap-2">
                {PRESETS.map((months) => {
                    const on = !open && value.value === months;

                    return (
                        <button
                            key={months}
                            type="button"
                            role="radio"
                            aria-checked={on}
                            className={chip}
                            onClick={() => {
                                setCustom(false);
                                onChange({ value: months, unit: 'months' });
                            }}
                            data-test={`${testId}-${months}`}
                        >
                            {t('billing.warranty_months', { count: months })}
                        </button>
                    );
                })}
                <button
                    type="button"
                    role="radio"
                    aria-checked={open}
                    className={chip}
                    onClick={() => setCustom(true)}
                    data-test={`${testId}-custom`}
                >
                    {t('billing.warranty_custom')}
                </button>
            </div>
            {open && (
                <div className="grid grid-cols-[1fr_2fr] gap-2">
                    <Input
                        aria-label={t('billing.warranty')}
                        inputMode="numeric"
                        value={String(value.value)}
                        onChange={(e) =>
                            onChange({
                                value: Math.min(
                                    999,
                                    Number(
                                        e.target.value.replace(/\D/g, '') || 0,
                                    ),
                                ),
                                unit: value.unit,
                            })
                        }
                        data-test={`${testId}-value`}
                    />
                    <NativeSelect
                        aria-label={t('billing.warranty_unit')}
                        value={value.unit}
                        onChange={(e) =>
                            onChange({
                                value: value.value,
                                unit: e.target.value,
                            })
                        }
                        data-test={`${testId}-unit`}
                    >
                        {units.map((unit) => (
                            <option key={unit.value} value={unit.value}>
                                {unit.label}
                            </option>
                        ))}
                    </NativeSelect>
                </div>
            )}
            {open && value.value === 0 && (
                <p className="text-xs text-muted-foreground">
                    {t('billing.no_warranty')}
                </p>
            )}
        </div>
    );
}

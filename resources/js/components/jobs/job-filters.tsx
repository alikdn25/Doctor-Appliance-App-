import { Check, ChevronDown, SlidersHorizontal, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { closeMatches } from '@/lib/close-match';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { filterOptions } from '@/routes/jobs';

type Key =
    | 'status'
    | 'city'
    | 'brand'
    | 'appliance'
    | 'technician'
    | 'from'
    | 'to';
type FilterOption = { value: string; label: string; count: number };
type Options = Record<
    'city' | 'brand' | 'appliance' | 'technician',
    FilterOption[]
>;

export type JobFilterState = {
    values: Record<Key, string>;
    chips: { key: Key; label: string }[];
    by_technician: boolean;
};

/** The filters as they stand in the address: only those that are on. */
export function filterQuery(state: JobFilterState): Record<string, string> {
    return toQuery(state.values);
}

const toQuery = (values: Record<Key, string>) =>
    Object.fromEntries(
        Object.entries(values)
            .filter(([, value]) => value !== '')
            .map(([key, value]) => [`f_${key}`, value]),
    );

/**
 * "Filters" next to a job search field (December 28 task), the same on My Jobs, Jobs and the calendar: the button with
 * the number of filters on, a sheet to choose them, and a chip over the results for each one.
 */
export function JobFilters({
    state,
    onChange,
    total,
    children,
}: {
    state: JobFilterState;
    /** The whole new set, ready for the address. */
    onChange: (query: Record<string, string>) => void;
    /** Jobs found now (null: nothing is searched). */
    total: number | null;
    /** The search field. */
    children: ReactNode;
}) {
    const t = useTrans();
    const [open, setOpen] = useState(false);
    const [options, setOptions] = useState<Options | null>(null);
    const { values, chips } = state;
    const set = (patch: Partial<Record<Key, string>>) =>
        onChange(toQuery({ ...values, ...patch }));

    useEffect(() => {
        if (!open) return;
        const controller = new AbortController();
        fetch(filterOptions().url, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((found: Options | null) => found && setOptions(found))
            .catch(() => undefined);

        return () => controller.abort();
    }, [open]);

    const clear = (
        <Button
            type="button"
            variant="ghost"
            size="sm"
            className="shrink-0"
            onClick={() => onChange({})}
            data-test="job-filters-clear"
        >
            {t('jobs.filter.clear_all')}
        </Button>
    );

    return (
        <div className="space-y-2">
            <div className="flex items-center gap-2">
                <div className="min-w-0 flex-1">{children}</div>
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    className="da-raised da-press inline-flex h-12 shrink-0 items-center gap-1.5 rounded-2xl px-3 text-sm font-semibold md:h-10"
                    data-test="job-filters-open"
                >
                    <SlidersHorizontal className="size-5" aria-hidden="true" />
                    {t('jobs.filter.button')}
                    {chips.length > 0 && (
                        <span
                            className="inline-flex size-6 items-center justify-center rounded-full bg-[#1e8cfd] text-xs text-white tabular-nums"
                            data-test="job-filters-count"
                        >
                            {chips.length}
                        </span>
                    )}
                </button>
            </div>

            {chips.length > 0 && (
                <div
                    className="flex flex-wrap items-center gap-2"
                    data-test="job-filter-chips"
                >
                    {chips.map((chip) => (
                        <button
                            key={chip.key}
                            type="button"
                            onClick={() => set({ [chip.key]: '' })}
                            aria-label={t('jobs.filter.remove', {
                                name: chip.label,
                            })}
                            className="da-chip da-press inline-flex h-10 max-w-full items-center gap-1.5 rounded-full px-3.5 text-sm font-medium"
                            data-test={`job-filter-chip-${chip.key}`}
                        >
                            <span className="truncate">{chip.label}</span>
                            <X className="size-4 shrink-0" aria-hidden="true" />
                        </button>
                    ))}
                    {clear}
                </div>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent
                    side="bottom"
                    className="max-h-[90dvh] gap-3 overflow-y-auto px-4 pt-4"
                    data-test="job-filters"
                >
                    <SheetHeader className="p-0 pr-12">
                        <SheetTitle>{t('jobs.filter.button')}</SheetTitle>
                        <SheetDescription className="sr-only">
                            {t('jobs.filter.hint')}
                        </SheetDescription>
                    </SheetHeader>

                    <Field label={t('jobs.filter.status')}>
                        <div className="grid grid-cols-3 gap-2">
                            {['open', 'closed', ''].map((status) => (
                                <button
                                    key={status}
                                    type="button"
                                    aria-pressed={values.status === status}
                                    onClick={() => set({ status })}
                                    className="da-chip da-press h-11 rounded-2xl text-sm font-semibold"
                                    data-test={`job-filter-status-${status || 'all'}`}
                                >
                                    {t(`jobs.filter.${status || 'all'}`)}
                                </button>
                            ))}
                        </div>
                    </Field>

                    {(['city', 'brand'] as const).map((key) => (
                        <ListFilter
                            key={key}
                            name={key}
                            label={t(`jobs.filter.${key}`)}
                            value={values[key]}
                            options={options?.[key] ?? null}
                            onChange={(value) => set({ [key]: value })}
                        />
                    ))}

                    <Field label={t('jobs.filter.appliance')}>
                        <Choice
                            name="appliance"
                            value={values.appliance}
                            options={options?.appliance ?? []}
                            chosen={chips}
                            onChange={(appliance) => set({ appliance })}
                        />
                    </Field>
                    {state.by_technician && (
                        <Field label={t('jobs.filter.technician')}>
                            <Choice
                                name="technician"
                                value={values.technician}
                                options={options?.technician ?? []}
                                chosen={chips}
                                onChange={(technician) => set({ technician })}
                            />
                        </Field>
                    )}

                    <div className="grid grid-cols-2 gap-3">
                        {(['from', 'to'] as const).map((key) => (
                            <Field key={key} label={t(`jobs.filter.${key}`)}>
                                <Input
                                    type="date"
                                    className="min-w-0 px-2 text-sm"
                                    aria-label={t(`jobs.filter.${key}`)}
                                    value={values[key]}
                                    onChange={(e) =>
                                        set({ [key]: e.target.value })
                                    }
                                    data-test={`job-filter-${key}`}
                                />
                            </Field>
                        ))}
                    </div>

                    <div className="sticky bottom-0 -mx-4 flex gap-2 border-t bg-background px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))]">
                        {chips.length > 0 && clear}
                        <Button
                            type="button"
                            className="flex-1"
                            onClick={() => setOpen(false)}
                            data-test="job-filters-show"
                        >
                            {total === null
                                ? t('jobs.filter.done')
                                : t('jobs.filter.show', { count: total })}
                        </Button>
                    </div>
                </SheetContent>
            </Sheet>
        </div>
    );
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="grid min-w-0 gap-1.5">
            <p className="text-sm font-semibold">{label}</p>
            {children}
        </div>
    );
}

function Choice({
    name,
    value,
    options,
    chosen,
    onChange,
}: {
    name: Key;
    value: string;
    options: FilterOption[];
    chosen: JobFilterState['chips'];
    onChange: (value: string) => void;
}) {
    const t = useTrans();

    return (
        <NativeSelect
            aria-label={t(`jobs.filter.${name}`)}
            value={value}
            onChange={(e) => onChange(e.target.value)}
            data-test={`job-filter-${name}`}
        >
            <option value="">{t('jobs.filter.any')}</option>
            {/* Chosen earlier, not in the list yet. */}
            {value !== '' && !options.some((o) => o.value === value) && (
                <option value={value}>
                    {chosen.find((c) => c.key === name)?.label ?? value}
                </option>
            )}
            {options.map((o) => (
                <option key={o.value} value={o.value}>
                    {o.label} ({o.count})
                </option>
            ))}
        </NativeSelect>
    );
}

/** City and Brand: a list that opens under the field, with a search in it. */
function ListFilter({
    name,
    label,
    value,
    options,
    onChange,
}: {
    name: 'city' | 'brand';
    label: string;
    value: string;
    options: FilterOption[] | null;
    onChange: (value: string) => void;
}) {
    const t = useTrans();
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const found = closeMatches(options ?? [], text);
    const choose = (next: string) => {
        onChange(next);
        setOpen(false);
        setText('');
    };

    return (
        <Field label={label}>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen(!open)}
                className="da-input flex h-12 w-full items-center justify-between gap-2 border px-3 text-left text-base"
                data-test={`job-filter-${name}`}
            >
                <span
                    className={cn(
                        'truncate',
                        value === '' && 'text-muted-foreground',
                    )}
                >
                    {value || t('jobs.filter.any')}
                </span>
                <ChevronDown
                    className={cn('size-5 shrink-0', open && 'rotate-180')}
                    aria-hidden="true"
                />
            </button>
            {open && (
                <div className="da-card space-y-2 p-2">
                    <Input
                        type="search"
                        value={text}
                        placeholder={t('ui.search')}
                        aria-label={`${label}: ${t('ui.search')}`}
                        onChange={(e) => setText(e.target.value)}
                        data-test={`job-filter-${name}-search`}
                    />
                    <ul className="max-h-56 overflow-y-auto">
                        {value !== '' && text === '' && (
                            <Item onClick={() => choose('')}>
                                {t('jobs.filter.any')}
                            </Item>
                        )}
                        {found.map((o) => (
                            <Item
                                key={o.value}
                                on={o.value === value}
                                onClick={() => choose(o.value)}
                                count={o.count}
                            >
                                {o.label}
                            </Item>
                        ))}
                        {options !== null && found.length === 0 && (
                            <li className="p-3 text-sm text-muted-foreground">
                                {t('jobs.filter.nothing')}
                            </li>
                        )}
                    </ul>
                </div>
            )}
        </Field>
    );
}

function Item({
    children,
    on = false,
    count,
    onClick,
}: {
    children: ReactNode;
    on?: boolean;
    count?: number;
    onClick: () => void;
}) {
    return (
        <li>
            <button
                type="button"
                onClick={onClick}
                aria-pressed={on}
                className="da-press flex min-h-11 w-full items-center gap-2 rounded-xl px-3 text-left text-base"
                data-test="job-filter-item"
            >
                <span className="min-w-0 flex-1 truncate">{children}</span>
                {on && <Check className="size-5 text-link" />}
                {count !== undefined && (
                    <span className="text-sm text-muted-foreground tabular-nums">
                        {count}
                    </span>
                )}
            </button>
        </li>
    );
}

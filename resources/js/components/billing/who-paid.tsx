import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** Who may have paid for a part: the technicians (those of the job first); null = the company. */
export type Buyers = {
    default: number | null;
    people: { id: number; name: string; on_job: boolean }[];
};

/**
 * "Who paid" (December 28 task): the company or a technician, who gets the full amount back on top of the share.
 * Without a technician to choose there is nothing to ask.
 */
export function WhoPaid({
    id,
    buyers,
    value,
    onChange,
    ask = false,
    label = true,
    className,
}: {
    id: string;
    buyers: Buyers | null | undefined;
    value: number | null;
    onChange: (value: number | null) => void;
    /** An old record nobody knows the buyer of: "Who paid?" until it is answered. */
    ask?: boolean;
    label?: boolean;
    className?: string;
}) {
    const t = useTrans();

    if (!buyers || buyers.people.length === 0) {
        return null;
    }

    const onJob = buyers.people.filter((person) => person.on_job);
    const others = buyers.people.filter((person) => !person.on_job);
    const options = (people: Buyers['people']) =>
        people.map((person) => (
            <option key={person.id} value={person.id}>
                {person.name}
            </option>
        ));

    return (
        <div className={cn('min-w-0', className)}>
            {label && (
                <label htmlFor={id} className="text-xs text-muted-foreground">
                    {t('expenses.buyer.label')}
                </label>
            )}
            <NativeSelect
                id={id}
                value={ask ? '' : (value ?? 'company')}
                aria-label={t('expenses.buyer.label')}
                onChange={(e) =>
                    e.target.value !== '' &&
                    onChange(
                        e.target.value === 'company'
                            ? null
                            : Number(e.target.value),
                    )
                }
                className="min-h-11"
                data-test="who-paid"
            >
                {ask && <option value="">{t('expenses.buyer.ask')}</option>}
                <option value="company">{t('expenses.buyer.company')}</option>
                {onJob.length > 0 && others.length > 0 ? (
                    <>
                        <optgroup label={t('expenses.buyer.on_job')}>
                            {options(onJob)}
                        </optgroup>
                        <optgroup label={t('expenses.buyer.others')}>
                            {options(others)}
                        </optgroup>
                    </>
                ) : (
                    options(buyers.people)
                )}
            </NativeSelect>
        </div>
    );
}

/** The value sent for a buyer: a user id, or "company". */
export const buyerValue = (id: number | null) => id ?? 'company';

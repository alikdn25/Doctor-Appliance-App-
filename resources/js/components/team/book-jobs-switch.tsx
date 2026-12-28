import { router } from '@inertiajs/react';
import { SwitchRow } from '@/components/ui/switch-row';
import { useTrans } from '@/lib/i18n';
import { bookJobs } from '@/routes/team';

/** "Can book jobs" of a technician (December 29 task): off until the Owner or an Admin turns it on. */
export function BookJobsSwitch({
    membershipId,
    checked,
}: {
    membershipId: number;
    checked: boolean;
}) {
    const t = useTrans();

    return (
        <div>
            <SwitchRow
                checked={checked}
                onChange={(can_book_jobs) =>
                    router.put(
                        bookJobs(membershipId).url,
                        { can_book_jobs },
                        { preserveScroll: true, preserveState: true },
                    )
                }
                label={t('cabinet.can_book_jobs')}
                testId="can-book-jobs"
            />
            <p className="px-1 text-xs text-muted-foreground">
                {t('cabinet.can_book_jobs_hint')}
            </p>
        </div>
    );
}

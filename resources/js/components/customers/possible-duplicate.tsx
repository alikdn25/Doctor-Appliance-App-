import { Link, router } from '@inertiajs/react';
import { UsersRound } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

export type PossibleDuplicate = {
    name: string;
    url: string;
    dismiss_url: string;
} | null;

/** "Possible duplicate": saved without a question while somebody else has the same phone (December 29 task). */
export function PossibleDuplicateNotice({
    duplicate,
}: {
    duplicate: PossibleDuplicate | undefined;
}) {
    const t = useTrans();

    if (!duplicate) return null;

    return (
        <section
            className="flex flex-wrap items-center gap-2 rounded-2xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950"
            data-test="possible-duplicate"
        >
            <UsersRound className="size-5 shrink-0" />
            <p className="min-w-0 flex-1">
                <span className="block font-semibold">
                    {t('customers.possible_duplicate')}
                </span>
                <Link href={duplicate.url} className="underline">
                    {t('customers.possible_duplicate_of', {
                        name: duplicate.name,
                    })}
                </Link>
            </p>
            <Button
                type="button"
                size="sm"
                variant="outline"
                onClick={() =>
                    router.post(
                        duplicate.dismiss_url,
                        {},
                        { preserveScroll: true },
                    )
                }
                data-test="not-duplicate"
            >
                {t('customers.not_duplicate')}
            </Button>
        </section>
    );
}

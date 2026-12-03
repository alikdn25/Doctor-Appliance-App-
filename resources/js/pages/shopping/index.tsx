import { Head, router } from '@inertiajs/react';
import { Check, Pencil, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { ScreenHeader } from '@/components/screen-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { MicButton } from '@/components/ui/mic-button';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import {
    clearBought,
    destroy,
    store,
    update,
} from '@/routes/shopping-list';

type Item = {
    id: number;
    title: string;
    quantity: string | null;
    store: string | null;
    bought: boolean;
};

/**
 * More → Shopping list (December 3 task): the person's own list. Type or dictate (RU | EN) and press Enter; quantity
 * and store are optional. A tick strikes the line through and moves it down; "Clear bought" removes those lines.
 */
export default function ShoppingList({ items }: { items: Item[] }) {
    const t = useTrans();
    const [title, setTitle] = useState('');
    const [quantity, setQuantity] = useState('');
    const [shop, setShop] = useState('');
    const [more, setMore] = useState(false);
    const [editing, setEditing] = useState<Item | null>(null);
    const hasBought = items.some((i) => i.bought);

    const add = (e: FormEvent) => {
        e.preventDefault();
        if (title.trim() === '') return;
        router.post(
            store().url,
            { title, quantity: quantity || null, store: shop || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setTitle('');
                    setQuantity('');
                    setShop('');
                },
            },
        );
    };
    const toggle = (item: Item) =>
        router.patch(
            update(item.id).url,
            { bought: !item.bought },
            { preserveScroll: true },
        );
    const remove = (item: Item) => {
        if (!window.confirm(t('shopping.confirm_remove', { name: item.title })))
            return;
        router.delete(destroy(item.id).url, { preserveScroll: true });
    };
    const saveEdit = (e: FormEvent) => {
        e.preventDefault();
        if (!editing) return;
        router.patch(
            update(editing.id).url,
            {
                title: editing.title,
                quantity: editing.quantity || null,
                store: editing.store || null,
            },
            { preserveScroll: true, onSuccess: () => setEditing(null) },
        );
    };

    return (
        <>
            <Head title={t('shopping.title')} />
            <ScreenHeader title={t('shopping.title')} />
            <div className="space-y-3 p-4">
                <p className="text-sm text-muted-foreground">
                    {t('shopping.description')}
                </p>
                <form onSubmit={add} className="space-y-2">
                    <div className="flex items-center gap-2">
                        <Input
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder={t('shopping.add_placeholder')}
                            enterKeyHint="done"
                            className="h-12 flex-1"
                            data-test="shopping-add"
                        />
                        <MicButton value={title} onChange={setTitle} />
                    </div>
                    {more ? (
                        <div className="grid grid-cols-2 gap-2">
                            <Input
                                value={quantity}
                                onChange={(e) => setQuantity(e.target.value)}
                                placeholder={t('shopping.quantity')}
                                aria-label={t('shopping.quantity')}
                            />
                            <Input
                                value={shop}
                                onChange={(e) => setShop(e.target.value)}
                                placeholder={t('shopping.store')}
                                aria-label={t('shopping.store')}
                            />
                        </div>
                    ) : (
                        <button
                            type="button"
                            className="text-xs text-primary underline"
                            onClick={() => setMore(true)}
                        >
                            {t('shopping.more')}
                        </button>
                    )}
                    <button type="submit" className="sr-only">
                        {t('shopping.add')}
                    </button>
                </form>

                {items.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('shopping.empty')}
                    </p>
                ) : (
                    <ul className="da-card divide-y">
                        {items.map((item) =>
                            editing?.id === item.id ? (
                                <li key={item.id} className="p-3">
                                    <form
                                        onSubmit={saveEdit}
                                        className="grid gap-2"
                                    >
                                        <Input
                                            value={editing.title}
                                            onChange={(e) =>
                                                setEditing({
                                                    ...editing,
                                                    title: e.target.value,
                                                })
                                            }
                                            autoFocus
                                        />
                                        <div className="grid grid-cols-2 gap-2">
                                            <Input
                                                value={editing.quantity ?? ''}
                                                placeholder={t(
                                                    'shopping.quantity',
                                                )}
                                                onChange={(e) =>
                                                    setEditing({
                                                        ...editing,
                                                        quantity:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                            <Input
                                                value={editing.store ?? ''}
                                                placeholder={t(
                                                    'shopping.store',
                                                )}
                                                onChange={(e) =>
                                                    setEditing({
                                                        ...editing,
                                                        store: e.target.value,
                                                    })
                                                }
                                            />
                                        </div>
                                        <div className="grid grid-cols-2 gap-2">
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() => setEditing(null)}
                                            >
                                                {t('shopping.cancel')}
                                            </Button>
                                            <Button type="submit">
                                                {t('shopping.save')}
                                            </Button>
                                        </div>
                                    </form>
                                </li>
                            ) : (
                                <li
                                    key={item.id}
                                    className="flex min-h-14 items-center gap-2 px-3"
                                    data-test="shopping-item"
                                >
                                    <button
                                        type="button"
                                        onClick={() => toggle(item)}
                                        aria-label={t('shopping.bought')}
                                        aria-pressed={item.bought}
                                        className={cn(
                                            'flex size-8 shrink-0 items-center justify-center rounded-full border-2',
                                            item.bought
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'border-muted-foreground/40',
                                        )}
                                    >
                                        {item.bought && (
                                            <Check className="size-4" />
                                        )}
                                    </button>
                                    <span
                                        className={cn(
                                            'min-w-0 flex-1',
                                            item.bought &&
                                                'text-muted-foreground line-through',
                                        )}
                                    >
                                        {item.title}
                                        {(item.quantity || item.store) && (
                                            <span className="block text-xs text-muted-foreground">
                                                {[item.quantity, item.store]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </span>
                                        )}
                                    </span>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-11"
                                        aria-label={t('shopping.edit')}
                                        onClick={() => setEditing(item)}
                                    >
                                        <Pencil />
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-11"
                                        aria-label={t('shopping.remove')}
                                        onClick={() => remove(item)}
                                    >
                                        <Trash2 />
                                    </Button>
                                </li>
                            ),
                        )}
                    </ul>
                )}
                {hasBought && (
                    <Button
                        variant="outline"
                        className="w-full"
                        onClick={() =>
                            router.post(
                                clearBought().url,
                                {},
                                { preserveScroll: true },
                            )
                        }
                        data-test="shopping-clear-bought"
                    >
                        {t('shopping.clear_bought')}
                    </Button>
                )}
            </div>
        </>
    );
}

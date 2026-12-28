import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowRightLeft,
    KeyRound,
    Mail,
    MoreHorizontal,
    Pencil,
    Plus,
    Trash2,
    UserRoundPen,
    Wallet,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import { FormField } from '@/components/form-field';
import { TransferSheet } from '@/components/jobs/transfer-sheet';
import { canReplace, MemberTransitions } from '@/components/member-transitions';
import type { TransitionMode } from '@/components/member-transitions';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { PhoneInput } from '@/components/ui/phone-input';
import { NativeSelect } from '@/components/ui/native-select';
import { BookJobsSwitch } from '@/components/team/book-jobs-switch';
import { useTrans } from '@/lib/i18n';
import { usePhone } from '@/lib/phone';
import {
    destroy,
    index,
    payouts,
    resendInvitation,
    resetPassword,
    store,
    update,
} from '@/routes/team';
import type { Option } from '@/types';

type Member = {
    id: number;
    user_id: number;
    name: string;
    email: string;
    phone: string | null;
    role: string;
    role_label: string;
    is_active: boolean;
    shows_in_calendar: boolean;
    can_book_jobs: boolean;
    brand_ids: number[];
    invitation_pending: boolean;
    is_self: boolean;
    can_manage: boolean;
    can_reset_password: boolean;
    can_view_payouts: boolean;
};

type Props = {
    members: Member[];
    roles: Option[];
    brands: { id: number; name: string }[];
    emailAvailable: boolean;
};

type MemberForm = {
    name: string;
    email: string;
    phone: string;
    role: string;
    is_active: boolean;
    shows_in_calendar: boolean;
    brand_ids: number[];
    password: string;
    password_confirmation: string;
};

export default function TeamIndex({
    members,
    roles,
    brands,
    emailAvailable,
}: Props) {
    const t = useTrans();
    const phone = usePhone();
    const country = usePage().props.auth.company?.country ?? 'US';
    const worksAlone = usePage().props.auth.company?.works_alone ?? false;
    const [transferring, setTransferring] = useState<Member | null>(null);
    const [editing, setEditing] = useState<Member | null>(null);
    const [open, setOpen] = useState(false);
    const [transition, setTransition] = useState<{
        member: Member;
        mode: TransitionMode;
    } | null>(null);

    const form = useForm<MemberForm>({
        name: '',
        email: '',
        phone: '',
        role: 'technician',
        is_active: true,
        shows_in_calendar: true,
        brand_ids: [],
        password: '',
        password_confirmation: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const openCreate = (role = 'technician') => {
        setEditing(null);
        form.reset();
        form.setData('role', role);
        form.clearErrors();
        setOpen(true);
    };
    const canAddTechnician = roles.some((r) => r.value === 'technician');
    // "Add technician" from "Who takes the job?" opens Team with ?add=technician: the Add member form at once.
    useEffect(() => {
        const asked = new URLSearchParams(window.location.search).get('add');
        if (asked && roles.some((r) => r.value === asked)) {
            openCreate(asked);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const passwordForm = useForm({ password: '', password_confirmation: '' });
    const [resetting, setResetting] = useState<Member | null>(null);
    const submitReset = (e: FormEvent) => {
        e.preventDefault();
        if (!resetting) return;
        passwordForm.put(resetPassword(resetting.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                passwordForm.reset();
                setResetting(null);
            },
        });
    };
    const needsPassword = !emailAvailable || form.data.role === 'technician';

    const openEdit = (member: Member) => {
        setEditing(member);
        form.clearErrors();
        form.setData({
            name: member.name,
            email: member.email,
            phone: phone(member.phone),
            role: member.role,
            is_active: member.is_active,
            shows_in_calendar: member.shows_in_calendar,
            brand_ids: member.brand_ids,
            password: '',
            password_confirmation: '',
        });
        setOpen(true);
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('password', 'password_confirmation');
                setOpen(false);
            },
        };

        if (editing) {
            form.put(update(editing.id).url, options);
        } else {
            form.post(store().url, options);
        }
    };

    const toggleBrand = (id: number, checked: boolean) =>
        form.setData(
            'brand_ids',
            checked
                ? [...form.data.brand_ids, id]
                : form.data.brand_ids.filter((b) => b !== id),
        );

    const remove = (member: Member) => {
        if (confirm(t('team.confirm_remove', { name: member.name }))) {
            router.delete(destroy(member.id).url, { preserveScroll: true });
        }
    };

    const brandNames = (ids: number[]) =>
        ids.length === 0
            ? t('team.all_brands')
            : brands
                  .filter((b) => ids.includes(b.id))
                  .map((b) => b.name)
                  .join(', ');

    return (
        <>
            <Head title={t('team.title')} />

            <div className="p-4">
                <PageHeader
                    title={t('team.title')}
                    description={t('team.description')}
                    actions={
                        <div className="flex flex-wrap gap-2">
                            {canAddTechnician && (
                                <Button
                                    onClick={() => openCreate('technician')}
                                    data-test="add-technician"
                                >
                                    <Plus /> {t('team.add_technician')}
                                </Button>
                            )}
                            {roles.length > 0 && (
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        openCreate(
                                            roles.find(
                                                (r) => r.value !== 'technician',
                                            )?.value ?? 'technician',
                                        )
                                    }
                                >
                                    <Plus /> {t('team.add')}
                                </Button>
                            )}
                        </div>
                    }
                />

                <InputError message={errors.member} className="mb-3" />

                <ul className="divide-y rounded-lg border">
                    {members.map((member) => (
                        <li
                            key={member.id}
                            className="flex items-center gap-3 px-4 py-3"
                        >
                            <div className="min-w-0 flex-1">
                                <div className="flex min-w-0 items-center gap-2">
                                    <span className="min-w-0 truncate font-medium">
                                        {member.name}
                                    </span>
                                    <Badge
                                        variant="outline"
                                        className="shrink-0"
                                    >
                                        {member.role_label}
                                    </Badge>
                                    {!member.is_active && (
                                        <Badge
                                            variant="secondary"
                                            className="shrink-0"
                                        >
                                            {t('common.inactive')}
                                        </Badge>
                                    )}
                                    {member.invitation_pending &&
                                        emailAvailable && (
                                            <Badge
                                                variant="secondary"
                                                className="shrink-0"
                                            >
                                                {t('team.invited')}
                                            </Badge>
                                        )}
                                </div>
                                <div className="truncate text-xs text-muted-foreground">
                                    {member.email.endsWith('@retired.invalid')
                                        ? t('team.retired_login')
                                        : member.email}{' '}
                                    {member.phone
                                        ? `· ${phone(member.phone)} `
                                        : ''}
                                    · {brandNames(member.brand_ids)}
                                </div>
                                {member.can_view_payouts && (
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="sm"
                                        className="mt-2 mr-2"
                                    >
                                        <Link
                                            href={payouts(member.id).url}
                                            data-test="member-payouts"
                                        >
                                            <Wallet /> {t('team.payouts')}
                                        </Link>
                                    </Button>
                                )}
                                {/* Transfer: tick this person's jobs and give them to someone else. */}
                                {member.is_active &&
                                    !worksAlone &&
                                    ['owner', 'admin', 'technician'].includes(
                                        member.role,
                                    ) && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            className="mt-2"
                                            onClick={() =>
                                                setTransferring(member)
                                            }
                                            data-test="member-transfer"
                                        >
                                            <ArrowRightLeft />{' '}
                                            {t('jobs.transfer.action')}
                                        </Button>
                                    )}
                            </div>
                            {member.can_manage && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-11 shrink-0"
                                            aria-label={t('team.actions', {
                                                name: member.name,
                                            })}
                                        >
                                            <MoreHorizontal />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem
                                            onSelect={() => openEdit(member)}
                                        >
                                            <Pencil /> {t('common.edit')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem
                                            onSelect={() =>
                                                setTransition({
                                                    member,
                                                    mode: 'transfer',
                                                })
                                            }
                                        >
                                            <ArrowRightLeft />{' '}
                                            {t('team.transfer_jobs')}
                                        </DropdownMenuItem>
                                        {canReplace(member) && (
                                            <DropdownMenuItem
                                                onSelect={() =>
                                                    setTransition({
                                                        member,
                                                        mode: 'replace',
                                                    })
                                                }
                                            >
                                                <UserRoundPen />{' '}
                                                {t('team.replace_technician')}
                                            </DropdownMenuItem>
                                        )}
                                        {member.can_reset_password && (
                                            <DropdownMenuItem
                                                onSelect={() => {
                                                    passwordForm.reset();
                                                    passwordForm.clearErrors();
                                                    setResetting(member);
                                                }}
                                                data-test="member-reset-password"
                                            >
                                                <KeyRound />{' '}
                                                {t('team.reset_password')}
                                            </DropdownMenuItem>
                                        )}
                                        {member.invitation_pending && (
                                            <DropdownMenuItem
                                                onSelect={() =>
                                                    router.post(
                                                        resendInvitation(
                                                            member.id,
                                                        ).url,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <Mail />{' '}
                                                {t('team.resend_invitation')}
                                            </DropdownMenuItem>
                                        )}
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            variant="destructive"
                                            onSelect={() => remove(member)}
                                        >
                                            <Trash2 /> {t('common.remove')}
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </li>
                    ))}
                </ul>
            </div>

            {transferring && (
                <TransferSheet
                    membershipId={transferring.id}
                    userId={transferring.user_id}
                    name={transferring.name}
                    onClose={() => setTransferring(null)}
                />
            )}

            {transition && (
                <MemberTransitions
                    member={transition.member}
                    members={members}
                    mode={transition.mode}
                    onClose={() => setTransition(null)}
                />
            )}

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {editing ? editing.name : t('team.add')}
                        </DialogTitle>
                        <DialogDescription>
                            {editing
                                ? editing.email
                                : t(
                                      emailAvailable
                                          ? 'team.add_description'
                                          : 'team.manual_access',
                                  )}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submit} className="grid gap-4">
                        {!editing && (
                            <>
                                <FormField
                                    id="name"
                                    label={t('team.fields.name')}
                                    error={errors.name}
                                >
                                    <Input
                                        id="name"
                                        value={form.data.name}
                                        onChange={(e) =>
                                            form.setData('name', e.target.value)
                                        }
                                        required
                                    />
                                </FormField>
                                <FormField
                                    id="email"
                                    label={t('team.fields.email')}
                                    error={errors.email}
                                >
                                    <Input
                                        id="email"
                                        type="email"
                                        value={form.data.email}
                                        onChange={(e) =>
                                            form.setData(
                                                'email',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </FormField>
                                <FormField
                                    id="phone"
                                    label={t('team.phone')}
                                    error={errors.phone}
                                >
                                    <PhoneInput
                                        id="phone"
                                        autoComplete="off"
                                        country={country}
                                        value={form.data.phone}
                                        onChange={(value) =>
                                            form.setData('phone', value)
                                        }
                                    />
                                </FormField>
                                {needsPassword && (
                                    <>
                                        {form.data.role === 'technician' && (
                                            <p className="text-xs text-muted-foreground">
                                                {t(
                                                    'team.technician_password_hint',
                                                )}
                                            </p>
                                        )}
                                        <FormField
                                            id="password"
                                            label={t('team.initial_password')}
                                            error={errors.password}
                                        >
                                            <Input
                                                id="password"
                                                type="password"
                                                autoComplete="new-password"
                                                value={form.data.password}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'password',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </FormField>
                                        <FormField
                                            id="password_confirmation"
                                            label={t('team.confirm_password')}
                                            error={errors.password_confirmation}
                                        >
                                            <Input
                                                id="password_confirmation"
                                                type="password"
                                                autoComplete="new-password"
                                                value={
                                                    form.data
                                                        .password_confirmation
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'password_confirmation',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </FormField>
                                    </>
                                )}
                            </>
                        )}

                        <FormField
                            id="role"
                            label={t('team.fields.role')}
                            error={errors.role}
                        >
                            <NativeSelect
                                id="role"
                                value={form.data.role}
                                onChange={(e) =>
                                    form.setData('role', e.target.value)
                                }
                            >
                                {roles.map((role) => (
                                    <option key={role.value} value={role.value}>
                                        {role.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </FormField>

                        {/* Brands only when the company has more than one. */}
                        {brands.length > 1 && (
                            <fieldset className="grid gap-2">
                                <legend className="mb-1 text-sm font-medium">
                                    {t('team.fields.brands')}
                                </legend>
                                <p className="text-xs text-muted-foreground">
                                    {t('team.brands_hint')}
                                </p>
                                {brands.map((brand) => (
                                    <label
                                        key={brand.id}
                                        className="flex min-h-9 items-center gap-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={form.data.brand_ids.includes(
                                                brand.id,
                                            )}
                                            onCheckedChange={(c) =>
                                                toggleBrand(
                                                    brand.id,
                                                    c === true,
                                                )
                                            }
                                        />
                                        {brand.name}
                                    </label>
                                ))}
                            </fieldset>
                        )}

                        {editing && (
                            <label className="flex min-h-9 items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.is_active}
                                    onCheckedChange={(c) =>
                                        form.setData('is_active', c === true)
                                    }
                                />
                                {t('team.fields.is_active')}
                            </label>
                        )}

                        {/* Saved at once, apart from the form: the Owner and Admins (December 29 task). */}
                        {editing?.role === 'technician' &&
                            form.data.role === 'technician' && (
                                <BookJobsSwitch
                                    membershipId={editing.id}
                                    checked={
                                        members.find((m) => m.id === editing.id)
                                            ?.can_book_jobs ?? false
                                    }
                                />
                            )}

                        {/* Goes on calls: offered as the technician when booking (UX-REDESIGN §7.1). Owner and Admin
                            only: a technician always goes on calls (December 3 task). */}
                        {['owner', 'admin'].includes(form.data.role) && (
                            <label className="flex min-h-9 items-start gap-2 text-sm">
                                <Checkbox
                                    className="mt-0.5"
                                    checked={form.data.shows_in_calendar}
                                    onCheckedChange={(c) =>
                                        form.setData(
                                            'shows_in_calendar',
                                            c === true,
                                        )
                                    }
                                />
                                <span>
                                    <span className="block">
                                        {t('team.fields.shows_in_calendar')}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {t('team.shows_in_calendar_hint')}
                                    </span>
                                </span>
                            </label>
                        )}

                        <Button type="submit" disabled={form.processing}>
                            {editing
                                ? t('common.save')
                                : t(
                                      emailAvailable && !needsPassword
                                          ? 'team.send_invitation'
                                          : 'team.add_without_email',
                                  )}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog
                open={resetting !== null}
                onOpenChange={(o) => !o && setResetting(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('team.reset_password')}</DialogTitle>
                        <DialogDescription>
                            {t('team.reset_password_hint', {
                                name: resetting?.name ?? '',
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitReset} className="grid gap-4">
                        <FormField
                            id="reset_password"
                            label={t('team.new_password')}
                            error={passwordForm.errors.password}
                        >
                            <Input
                                id="reset_password"
                                type="password"
                                autoComplete="new-password"
                                value={passwordForm.data.password}
                                onChange={(e) =>
                                    passwordForm.setData(
                                        'password',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </FormField>
                        <FormField
                            id="reset_password_confirmation"
                            label={t('team.confirm_password')}
                        >
                            <Input
                                id="reset_password_confirmation"
                                type="password"
                                autoComplete="new-password"
                                value={passwordForm.data.password_confirmation}
                                onChange={(e) =>
                                    passwordForm.setData(
                                        'password_confirmation',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </FormField>
                        <Button
                            type="submit"
                            disabled={passwordForm.processing}
                        >
                            {t('common.save')}
                        </Button>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

TeamIndex.layout = {
    breadcrumbs: [{ title: 'team.title', href: index() }],
};

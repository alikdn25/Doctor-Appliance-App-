<?php

namespace App\Support\Billing;

use App\Actions\Billing\CashLedger;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Payouts\JobCrew;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * "Who has the cash" (December 26 task): the technicians of the job and the Owner. By default the person marking the
 * payment; when they are not on the job (the Owner closing it from the office), the job's technician. Must run in a
 * tenant context.
 */
class CashHolders
{
    /**
     * What every window with Cash needs.
     *
     * @return array{people: list<array{id: int, name: string}>, holder_id: int|null}
     */
    public static function setup(?ServiceJob $job, User $actor): array
    {
        return [
            'people' => self::people($job, $actor),
            'holder_id' => self::default($job, $actor),
        ];
    }

    /**
     * @param  User|null  $current  Who has it now: stays in the list even when off the job
     * @return list<array{id: int, name: string}>
     */
    public static function people(?ServiceJob $job, User $actor, ?User $current = null): array
    {
        $people = $job === null ? [] : array_map(fn (array $person) => $person['name'], self::crew($job));
        // A technician, or the office on a call of their own.
        if ($actor->hasRole(UserRole::Technician) || ($actor->hasRole(UserRole::Admin) && ($job === null || $job->isAssigned($actor)))) {
            $people[$actor->id] ??= $actor->name;
        }
        foreach (self::owners() as $owner) {
            $people[$owner->id] = self::label($owner);
        }
        if ($current !== null) {
            $people[$current->id] ??= $current->name;
        }

        return array_map(fn (int $id, string $name) => ['id' => $id, 'name' => $name], array_keys($people), $people);
    }

    public static function default(?ServiceJob $job, User $actor): ?int
    {
        if ($job === null || $actor->hasRole(UserRole::Technician) || $job->isAssigned($actor)) {
            return $actor->id;
        }

        return array_key_first(self::crew($job)) ?? ($actor->hasRole(UserRole::Owner) ? $actor->id : self::owners()->first()?->id);
    }

    /**
     * The person picked, or the default when nobody was.
     */
    public static function resolve(?ServiceJob $job, User $actor, int|string|null $picked, ?User $current = null): User
    {
        $id = filled($picked) ? (int) $picked : ($current !== null ? $current->id : self::default($job, $actor));

        if (filled($picked) && ! in_array($id, array_column(self::people($job, $actor, $current), 'id'), true)) {
            throw ValidationException::withMessages(['cash_holder_id' => __('cash.wrong_holder')]);
        }

        return $id === null ? $actor : User::query()->findOrFail($id);
    }

    /** "Owner", or the name when the company has several. */
    public static function label(User $user): string
    {
        $owners = self::owners();

        return $owners->count() === 1 && $owners->first()->id === $user->id ? __('cash.owner') : $user->name;
    }

    /**
     * "Cash: $315 · Anton" on the job: its cash payments, and whether this person may correct each.
     *
     * @return list<array<string, mixed>>
     */
    public static function onJob(ServiceJob $job, User $user): array
    {
        if (! $user->hasRole(UserRole::Owner, UserRole::Admin, UserRole::Technician)) {
            return [];
        }

        return Payment::query()->valid()->whereNull('refunded_payment_id')->where('method', PaymentMethod::Cash->value)
            ->whereIn('invoice_id', $job->invoices->modelKeys())->orderBy('id')->get()
            ->map(fn (Payment $payment) => self::row($payment, $job, $user))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(Payment $payment, ?ServiceJob $job, User $user): array
    {
        $holder = CashLedger::current($payment)?->user;
        $canEdit = Gate::forUser($user)->allows('editCash', $payment);

        return [
            'payment_id' => $payment->id,
            'amount' => Money::format($payment->amount, $payment->currency, currentCompany()->locale),
            'amount_input' => Money::input($payment->amount, $payment->currency),
            'holder' => $holder === null ? null : self::label($holder),
            'holder_id' => $holder?->id,
            'can_edit' => $canEdit,
            'people' => $canEdit ? self::people($job, $user, $holder) : [],
        ];
    }

    /**
     * @return array<int, array{name: string, percent: float|null}>
     */
    private static function crew(ServiceJob $job): array
    {
        return JobCrew::technicians((int) $job->company_id, [$job->id])[$job->id] ?? [];
    }

    /**
     * @return Collection<int, User>
     */
    private static function owners(): Collection
    {
        return Membership::query()->where('role', UserRole::Owner->value)->where('is_active', true)->with('user')->orderBy('id')->get()->pluck('user')->values();
    }
}

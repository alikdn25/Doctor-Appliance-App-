<?php

namespace App\Policies;

use App\Actions\Billing\CashLedger;
use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\User;
use App\Policies\Concerns\AccessesJobs;
use App\Support\Billing\CashOnHand;

class PaymentPolicy
{
    use AccessesJobs;

    /**
     * The office voids a payment entered by mistake. Online payments are refunded at the provider.
     */
    public function void(User $user, Payment $payment): bool
    {
        return $this->inCurrentCompany($payment)
            && ! $payment->isVoid()
            && $payment->provider === null
            && $this->managesJob($user, $payment->invoice->job);
    }

    /** Any saved payment can be corrected (owner's task of November 25); provider data stays as it came. */
    public function edit(User $user, Payment $payment): bool
    {
        return $this->inCurrentCompany($payment)
            && $payment->invoice !== null
            && $user->can('view', $payment->invoice);
    }

    /**
     * The amount, method and holder of a cash payment (December 26 task): the office always; a technician only the cash
     * they have themselves, until it is handed over or taken off a payout.
     */
    public function editCash(User $user, Payment $payment): bool
    {
        if ($payment->isVoid() || ! $this->edit($user, $payment)) {
            return false;
        }

        if ($this->managesJob($user, $payment->invoice->job()->withTrashed()->firstOrFail())) {
            return true;
        }

        return $user->hasRole(UserRole::Technician)
            && CashLedger::current($payment)?->user_id === $user->id
            && ! (new CashOnHand($user))->settled($payment);
    }
}

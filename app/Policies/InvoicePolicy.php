<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;
use App\Policies\Concerns\AccessesJobs;

/**
 * Invoices follow their job: the office of the job's brand and the people assigned to the job
 * (technicians invoice and take payment on site). Voiding is for the office.
 */
class InvoicePolicy
{
    use AccessesJobs;

    /**
     * The list of all invoices (office).
     */
    public function viewAny(User $user): bool
    {
        return $this->isOffice($user) || $this->isSales($user);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        // Sales: only the invoices they made.
        if ($this->isSales($user)) {
            return $this->inCurrentCompany($invoice) && (int) $invoice->created_by === $user->id;
        }

        return $this->inCurrentCompany($invoice) && $this->seesJob($user, $invoice->job);
    }

    public function update(User $user, Invoice $invoice): bool
    {
        // Sales never change a paid (or partly paid) or void invoice.
        if ($this->isSales($user)) {
            return $this->view($user, $invoice) && ! $invoice->isVoid() && $invoice->amount_paid <= 0 && $invoice->paid_at === null;
        }

        // Sent, paid and void invoices can be corrected too (owner's task of November 25).
        return $this->view($user, $invoice);
    }

    /**
     * Taking or marking a payment: never Sales.
     */
    public function recordPayment(User $user, Invoice $invoice): bool
    {
        return ! $this->isSales($user) && $this->view($user, $invoice) && ! $invoice->isVoid() && $invoice->balance > 0;
    }

    /**
     * "Send receipt" (December 4 task): Owner, Admin, and a technician on their own jobs, once anything was paid.
     */
    public function sendReceipt(User $user, Invoice $invoice): bool
    {
        return $this->isFieldMember($user) && $this->view($user, $invoice) && ! $invoice->isVoid()
            && $invoice->payments()->whereNull('voided_at')->exists();
    }

    /**
     * Giving money back (as settled): the office.
     */
    public function refund(User $user, Invoice $invoice): bool
    {
        return $this->inCurrentCompany($invoice) && $this->managesJob($user, $invoice->job) && ! $invoice->isVoid() && $invoice->amount_paid > 0;
    }

    public function void(User $user, Invoice $invoice): bool
    {
        return $this->inCurrentCompany($invoice) && $this->managesJob($user, $invoice->job) && ! $invoice->isVoid();
    }
}

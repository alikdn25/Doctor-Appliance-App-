<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePaymentLink;
use App\Payments\PaymentProviders;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * An online payment link is always for what is left (December 29 task): after a payment taken here the link for the old
 * balance is over, at once in the app and from the queue at the provider. The next link is made for the new balance.
 */
class RetirePaymentLinks implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<int>  $linkIds
     */
    public function __construct(public int $companyId, public array $linkIds) {}

    public static function for(Invoice $invoice): void
    {
        $old = InvoicePaymentLink::query()->where('invoice_id', $invoice->id)->where('status', InvoicePaymentLink::ACTIVE)
            ->where('amount', '!=', max(0, $invoice->balance))->pluck('id')->all();
        if ($old === []) {
            return;
        }

        InvoicePaymentLink::query()->whereKey($old)->update(['status' => InvoicePaymentLink::REPLACED]);
        self::dispatch((int) $invoice->company_id, $old)->afterCommit();
    }

    public function handle(CurrentCompany $tenancy, PaymentProviders $providers): void
    {
        $company = Company::query()->find($this->companyId);
        if ($company === null) {
            return;
        }

        $tenancy->runAs($company, function () use ($company, $providers) {
            foreach (InvoicePaymentLink::query()->whereKey($this->linkIds)->where('status', InvoicePaymentLink::REPLACED)->get() as $link) {
                $providers->find($link->provider)?->cancelPaymentLink($company, $link->provider_link_id);
            }
        });
    }
}

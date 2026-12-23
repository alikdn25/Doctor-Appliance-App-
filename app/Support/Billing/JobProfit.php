<?php

namespace App\Support\Billing;

use App\Enums\InvoiceStatus;
use App\Models\BusinessExpense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobCostItem;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Models\TaxRate;

/**
 * Profit of a job, in minor units of the company currency:
 * revenue without taxes (non-void invoices, less refunds given as settled)
 * − cost of every line (billed and internal) and of the job's cost lines (parts/materials on no invoice;
 *   supplier tax that is not recoverable included) and of the business expenses entered for it
 *   (price plus tax that is not recovered)
 * − processor fees (e.g. Square) on its payments.
 */
class JobProfit
{
    /**
     * Revenue without taxes and costs of many jobs in a few queries, for the technicians' shares: the same amounts as
     * for() with every cost counted; processor fees are not a cost here.
     *
     * @param  list<int>  $jobIds
     * @return array<int, array{revenue: int, cost: int}>
     */
    public static function many(array $jobIds): array
    {
        $currency = currentCompany()->currency;
        $result = array_fill_keys($jobIds, ['revenue' => 0, 'cost' => 0]);

        if ($jobIds === []) {
            return $result;
        }

        foreach (Invoice::query()->whereIn('service_job_id', $jobIds)->where('currency', $currency)
            ->where('status', '!=', InvoiceStatus::Void->value)->with('items')->get() as $invoice) {
            $result[$invoice->service_job_id]['revenue'] += $invoice->revenueAfterRefunds();
            $result[$invoice->service_job_id]['cost'] += (int) $invoice->items->sum(fn (InvoiceItem $item) => $item->totalCost());
        }
        foreach (JobCostItem::query()->whereIn('service_job_id', $jobIds)->where('currency', $currency)->get() as $item) {
            $result[$item->service_job_id]['cost'] += $item->totalCost();
        }
        $recoverable = TaxRate::query()->where('is_recoverable', true)->pluck('id')->all();
        foreach (BusinessExpense::query()->whereIn('service_job_id', $jobIds)->where('currency', $currency)->get() as $expense) {
            $result[$expense->service_job_id]['cost'] += $expense->cost($recoverable);
        }

        return $result;
    }

    /**
     * @return array{revenue: int, cost: int|null, fees: int, profit: int|null, margin: float|null}
     */
    /**
     * @param  bool  $allCosts  Count every purchase cost (the Owner's company totals); otherwise the result is
     *                          hidden when it includes another person's private cost.
     */
    public static function for(ServiceJob $job, bool $allCosts = false): array
    {
        $currency = currentCompany()->currency;
        $invoices = Invoice::query()->where('service_job_id', $job->id)->where('currency', $currency)
            ->where('status', '!=', InvoiceStatus::Void->value)->with('items')->get();

        $revenue = 0;
        $cost = 0;

        foreach ($invoices as $invoice) {
            // Settled refunds take their amount without taxes back.
            $revenue += $invoice->revenueAfterRefunds();
            $cost += $invoice->items->sum(fn (InvoiceItem $item) => $item->totalCost());
        }

        $cost += JobCostItem::query()->where('service_job_id', $job->id)->where('currency', $currency)
            ->get()->sum(fn (JobCostItem $item) => $item->totalCost());
        $recoverable = TaxRate::query()->where('is_recoverable', true)->pluck('id')->all();
        $cost += BusinessExpense::query()->where('service_job_id', $job->id)->where('currency', $currency)
            ->get()->sum(fn (BusinessExpense $expense) => $expense->cost($recoverable));
        $fees = (int) Payment::query()->valid()->whereIn('invoice_id', $invoices->pluck('id'))->sum('processing_fee');
        $profit = $revenue - $cost - $fees;
        $private = ! $allCosts && $invoices->contains(fn (Invoice $invoice) => $invoice->items->contains(fn (InvoiceItem $item) => $item->unit_cost !== null && ! CostAccess::owns(auth()->user(), $item)));

        return [
            'revenue' => $revenue,
            'cost' => $private ? null : $cost,
            'fees' => $fees,
            'profit' => $private ? null : $profit,
            'margin' => ! $private && $revenue > 0 ? round($profit / $revenue * 100, 1) : null,
        ];
    }
}

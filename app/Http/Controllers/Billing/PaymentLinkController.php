<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CreateInvoicePaymentLink;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Payments\PaymentProviderException;
use App\Support\Billing\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * "Pay online": a provider payment link for the invoice balance, shown as a link and a QR code.
 */
class PaymentLinkController extends Controller
{
    public function store(Request $request, Invoice $invoice, CreateInvoicePaymentLink $create): RedirectResponse|JsonResponse
    {
        Gate::authorize('recordPayment', $invoice);

        try {
            $link = $create->handle($invoice, $request->user());
        } catch (PaymentProviderException $e) {
            throw ValidationException::withMessages(['payment_link' => $e->getMessage()]);
        }

        // "Send payment link" on the payment screens: the link for what is left now, and whom to text it.
        if ($request->expectsJson()) {
            $amount = Money::format($link->amount, $link->currency, currentCompany()->locale);

            return response()->json([
                'url' => $link->url,
                'amount' => $amount,
                'phone' => $invoice->customer?->primaryPhone?->number,
                'text' => __('charges.link.text', ['number' => $invoice->number, 'amount' => $amount, 'url' => $link->url]),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.links.created')]);

        return back();
    }
}

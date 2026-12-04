<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SendDocument;
use App\Enums\EstimateStatus;
use App\Enums\MessageKind;
use App\Enums\SmsMode;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Jobs\JobMessageController;
use App\Messaging\MessagingPresenter;
use App\Messaging\Messenger;
use App\Messaging\ReviewRequests;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Support\Billing\DocumentPdf;
use App\Support\Billing\PublicDocument;
use App\Support\Payments\ReceiptSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * PDF download and sending by email, for estimates and invoices alike.
 * Everyone who can see the document can do both (office, and technicians on their jobs).
 */
class DocumentDeliveryController extends Controller
{
    public function estimatePdf(Estimate $estimate): Response
    {
        return $this->pdf($estimate);
    }

    public function invoicePdf(Invoice $invoice): Response
    {
        return $this->pdf($invoice);
    }

    public function sendEstimate(Request $request, Estimate $estimate, SendDocument $send): RedirectResponse
    {
        // A replaced version is history; the newest version is the one to send.
        abort_if($estimate->status === EstimateStatus::Revised, 422);

        return $this->send($request, $estimate, $send);
    }

    public function sendInvoice(Request $request, Invoice $invoice, SendDocument $send): RedirectResponse
    {
        abort_if($invoice->isVoid(), 422);

        return $this->send($request, $invoice, $send);
    }

    public function smsEstimate(Request $request, Estimate $estimate, Messenger $messenger): RedirectResponse
    {
        abort_if($estimate->status === EstimateStatus::Revised, 422);

        return $this->sms($request, $estimate, $messenger);
    }

    /**
     * "Send by SMS" in Automatic mode: the estimate's link by text from the company number (invoices go by email only).
     */
    private function sms(Request $request, Estimate|Invoice $document, Messenger $messenger): RedirectResponse
    {
        Gate::authorize('view', $document);
        abort_unless(currentCompany()->sms_mode === SmsMode::Automatic, 404);

        $document->loadMissing(['customer', 'job']);
        $message = $messenger->sms(
            MessageKind::EstimateLink,
            $document->customer,
            $document->job,
            MessagingPresenter::documentText($document),
            $request->user(),
        );

        if ($message->status !== 'blocked') {
            $document->forceFill(['sent_at' => now(), 'edited_after_send_at' => null, 'sent_to' => $message->to,
                ...($document instanceof Estimate ? ['followup_processed_at' => null] : []),
            ])->saveQuietly();
        }

        return JobMessageController::result($message->status, $message->status_reason, $message->send_after);
    }

    private function pdf(Estimate|Invoice $document): Response
    {
        Gate::authorize('view', $document);

        return response(DocumentPdf::render($document), 200, [
            'Content-Type' => 'application/pdf',
            // "Download PDF" (?download=1) saves the file; "Preview PDF" opens it.
            'Content-Disposition' => (request()->boolean('download') ? 'attachment' : 'inline').'; filename="'.DocumentPdf::filename($document).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function estimateLink(Estimate $estimate): JsonResponse
    {
        abort_if($estimate->status === EstimateStatus::Revised, 422);

        return $this->link($estimate);
    }

    public function invoiceLink(Invoice $invoice): JsonResponse
    {
        abort_if($invoice->isVoid(), 422);

        return $this->link($invoice);
    }

    /**
     * "Copy link" under Send: the customer's online page, made on first use.
     */
    private function link(Estimate|Invoice $document): JsonResponse
    {
        Gate::authorize('view', $document);

        return response()->json(['url' => PublicDocument::url($document)]);
    }

    /**
     * "Send receipt" at any time once anything was paid (December 4 task): never sent by itself, only when someone
     * taps it, as many times as needed.
     */
    public function sendReceipt(Request $request, Invoice $invoice, ReceiptSender $receipts): RedirectResponse
    {
        Gate::authorize('sendReceipt', $invoice);

        $email = $request->validate(['email' => ['required', 'email', 'max:255']], [], ['email' => __('documents.to')])['email'];

        $receipts->send($invoice, $email, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('documents.receipt.sent', ['email' => mb_strtolower(trim($email))])]);

        return back();
    }

    /**
     * "Send receipt" on a job: every invoice of the job with a payment.
     */
    public function sendJobReceipt(Request $request, ServiceJob $job, ReceiptSender $receipts): RedirectResponse
    {
        Gate::authorize('view', $job);
        $invoices = ReceiptSender::jobInvoices($job, $request->user());
        abort_if($invoices->isEmpty(), 403);

        $email = $request->validate(['email' => ['required', 'email', 'max:255']], [], ['email' => __('documents.to')])['email'];

        foreach ($invoices as $invoice) {
            $receipts->send($invoice, $email, $request->user());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('documents.receipt.sent', ['email' => mb_strtolower(trim($email))])]);

        return back();
    }

    private function send(Request $request, Estimate|Invoice $document, SendDocument $send): RedirectResponse
    {
        Gate::authorize('view', $document);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
        ], [], ['email' => __('documents.to'), 'message' => __('documents.message')]);

        $send->handle($document, $data['email'], $data['message'], $request->user());

        // An invoice goes by email only: an email typed for a customer who had none is kept on the customer.
        if ($document instanceof Invoice && $document->customer !== null) {
            ReviewRequests::keepEmail($document->customer, $data['email']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('documents.sent', [
            'kind' => __($document instanceof Invoice ? 'documents.invoice' : 'documents.estimate'),
            'email' => $data['email'],
        ])]);

        return back();
    }
}

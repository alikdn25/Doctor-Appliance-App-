<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\SendDocument;
use App\Actions\Billing\SyncJobBillingStatus;
use App\Enums\EstimateStatus;
use App\Enums\MessageKind;
use App\Enums\SmsMode;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Jobs\JobMessageController;
use App\Messaging\MessagingPresenter;
use App\Messaging\Messenger;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\ServiceJob;
use App\Support\Billing\DocumentPdf;
use App\Support\Billing\PublicDocument;
use App\Support\Jobs\JobPayer;
use App\Support\Messaging\SendTargets;
use App\Support\Payments\ReceiptSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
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

    /** "See what the customer sees": the customer's own page, opened by the office (not counted as opened by them). */
    public function customerView(Invoice $invoice): RedirectResponse
    {
        Gate::authorize('view', $invoice);
        abort_if($invoice->isVoid(), 404);

        return redirect()->to(route('documents.public', PublicDocument::token($invoice)));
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
        JobPayer::required($document->job);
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
     * taps it, as many times as needed; to the ticked emails and / or by SMS (December 5 task).
     */
    public function sendReceipt(Request $request, Invoice $invoice, ReceiptSender $receipts): RedirectResponse
    {
        Gate::authorize('sendReceipt', $invoice);

        return $this->receipts($request, collect([$invoice]), $receipts);
    }

    /**
     * "Send receipt" on a job: every invoice of the job with a payment.
     */
    public function sendJobReceipt(Request $request, ServiceJob $job, ReceiptSender $receipts): RedirectResponse
    {
        Gate::authorize('view', $job);
        $invoices = ReceiptSender::jobInvoices($job, $request->user());
        abort_if($invoices->isEmpty(), 403);

        return $this->receipts($request, $invoices, $receipts);
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     */
    private function receipts(Request $request, Collection $invoices, ReceiptSender $receipts): RedirectResponse
    {
        $first = $invoices->first()->loadMissing(['customer', 'job']);
        JobPayer::required($first->job);
        $targets = SendTargets::read($request);

        $sms = SendTargets::deliver($targets, $first->customer, $first->job, MessageKind::Receipt,
            fn () => ReceiptSender::smsText($invoices),
            function (array $emails) use ($invoices, $receipts, $request) {
                foreach ($emails as $email) {
                    foreach ($invoices as $invoice) {
                        $receipts->send($invoice, $email, $request->user());
                    }
                }
            },
            $request->user());

        if ($sms !== null) {
            foreach ($invoices as $invoice) {
                $receipts->record($invoice, 'SMS '.$sms->to);
            }
        }

        Inertia::flash('toast', SendTargets::toast('documents.receipt.sent', [], $targets, $sms));

        return back();
    }

    private function send(Request $request, Estimate|Invoice $document, SendDocument $send): RedirectResponse
    {
        Gate::authorize('view', $document);
        JobPayer::required($document->job);

        $request->validate(['message' => ['nullable', 'string', 'max:5000']], [], ['message' => __('documents.message')]);
        // The email needs its message; an SMS-only send has none.
        $byEmail = ! $request->has('channels') || in_array('email', (array) $request->input('channels'), true);
        $messageErrors = $byEmail && blank($request->input('message'))
            ? ['message' => __('validation.required', ['attribute' => __('documents.message')])]
            : [];
        try {
            $targets = SendTargets::read($request);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([...$e->errors(), ...$messageErrors]);
        }
        if ($messageErrors !== []) {
            throw ValidationException::withMessages($messageErrors);
        }
        $document->loadMissing(['customer', 'job']);
        $invoice = $document instanceof Invoice;

        $sms = SendTargets::deliver($targets, $document->customer, $document->job,
            $invoice ? MessageKind::InvoiceLink : MessageKind::EstimateLink,
            fn () => MessagingPresenter::documentText($document),
            fn (array $emails) => $send->handle($document, $emails, (string) $request->input('message'), $request->user()),
            $request->user());

        // Sent only by SMS: the document is still marked sent, to the phone.
        if ($sms !== null && $targets['emails'] === []) {
            $document->forceFill(['sent_at' => now(), 'edited_after_send_at' => null, 'sent_to' => $sms->to,
                ...($document instanceof Estimate ? ['followup_processed_at' => null] : []),
            ])->saveQuietly();
            if ($invoice && $document->job !== null) {
                app(SyncJobBillingStatus::class)->handle($document->job, $request->user());
            }
        }

        Inertia::flash('toast', SendTargets::toast('documents.sent', [
            'kind' => __($invoice ? 'documents.invoice' : 'documents.estimate'),
        ], $targets, $sms));

        return back();
    }
}

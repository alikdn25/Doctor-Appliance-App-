<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Jobs\JobCloseOutController;
use App\Messaging\ReviewRequests;
use App\Models\GoogleProfile;
use App\Models\Payment;
use App\Payments\PaymentProviderException;
use App\Payments\Square\SquareProvider;
use App\Support\Billing\Money;
use App\Support\Payments\PaymentReceipt;
use App\Support\Reports\ServiceReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Paid screen (owner's task of November 21) after Charge reader / Cash / E-transfer, and from the "Invoice #N
 * paid" notification of an online payment: amount, way of payment, invoice number, and Send receipt (email only:
 * the customer's email or one typed there, the other details when missing, Request review). Nothing goes before Send.
 */
class PaidController extends Controller
{
    /**
     * "+ Add report" on Charge reader / New charge (December 3 task): the text and the photos (camera or gallery) taken
     * before the charge, saved on the paid invoice after the payment; they go into the receipt PDF.
     */
    public function report(Request $request, Payment $payment): JsonResponse
    {
        Gate::authorize('takeCharges');
        $invoice = $payment->invoice ?? abort(404);
        Gate::authorize('view', $invoice);
        abort_if($invoice->service_job_id === null, 404);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:20000'],
            'photos' => ['nullable', 'array', 'max:20'],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:15360'],
        ]);
        $job = $invoice->job()->firstOrFail();
        $text = trim((string) ($data['text'] ?? ''));
        $files = $request->file('photos', []);

        if ($text === '' && $files === []) {
            return response()->json(['saved' => false]);
        }

        $uploaded = ServiceReport::upload($job, $files, $request->user());
        $existing = $invoice->reportPhotos()->orderBy('position')->get(['job_photo_id', 'caption'])
            ->map(fn ($p) => ['job_photo_id' => $p->job_photo_id, 'caption' => $p->caption])->all();
        $invoice->forceFill([
            'has_report' => true,
            'report_text' => $text !== '' ? $text : $invoice->report_text,
        ])->save();
        ServiceReport::sync($invoice, $job->id, [...$existing, ...array_map(fn (array $p) => ['job_photo_id' => $p['id']], $uploaded)]);

        return response()->json(['saved' => true]);
    }

    public function show(Payment $payment): Response
    {
        $invoice = $payment->invoice ?? abort(404);
        Gate::authorize('view', $invoice);
        $invoice->loadMissing(['customer.primaryEmail', 'job.brand', 'brand']);
        $customer = $invoice->customer;
        $company = currentCompany();
        $profiles = GoogleProfile::query()->orderBy('label')->get(['id', 'label', 'review_url']);
        $default = $invoice->job?->brand?->google_profile_id;
        $property = $customer->primaryProperty()->first();
        $phone = $customer->phones()->orderByDesc('is_primary')->orderBy('id')->value('number');

        return Inertia::render('payments/paid', [
            'payment' => [
                'id' => $payment->id,
                'amount' => Money::format($payment->amount, $payment->currency, $company->locale),
                'method' => PaymentReceipt::methodLabel($payment),
                'reference' => $payment->reference,
                'tip' => $payment->tip_amount > 0 ? Money::format($payment->tip_amount, $payment->currency, $company->locale) : null,
            ],
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'status' => $invoice->status->value,
                'paid' => $invoice->balance <= 0,
                'balance' => Money::format($invoice->balance, $invoice->currency, $company->locale),
                'url' => route('invoices.show', $invoice),
                'job_url' => $invoice->service_job_id ? route('jobs.show', $invoice->service_job_id) : null,
            ],
            'customer' => [
                'walk_in' => $customer->is_walk_in,
                'name' => $customer->display_name,
                'first_name' => $customer->is_walk_in ? '' : (string) $customer->first_name,
                'last_name' => $customer->is_walk_in ? '' : (string) $customer->last_name,
                'phone' => $customer->is_walk_in ? '' : (string) $phone,
                'email' => $customer->is_walk_in ? '' : (string) $customer->primaryEmail?->email,
                'has_address' => ! $customer->is_walk_in && filled($property?->line1),
            ],
            'profiles' => $profiles->map(fn (GoogleProfile $p) => [
                'id' => $p->id,
                'label' => $p->label,
                'text' => ReviewRequests::text($customer, $invoice->job?->brand?->name ?? $invoice->brand?->name, $p),
            ])->values(),
            'default_profile_id' => match (true) {
                $profiles->contains('id', $default) => $default,
                $profiles->count() === 1 => $profiles->first()->id,
                default => null,
            },
            'send_url' => route('payments.send-receipt', $payment),
            // Refund from here too (owner's task of November 26).
            'refund' => Gate::allows('refund', $invoice) ? InvoiceController::refundSetup($invoice) : null,
            'currency' => $invoice->currency,
            // "Receipt & review" and Done (owner's task of November 26): for a job's customer; a Walk-in keeps the
            // details form above.
            'close_step' => $invoice->job !== null && ! $customer->is_walk_in ? [
                'done_url' => route('payments.done', $payment),
                ...JobCloseOutController::reviewStep($invoice->job, request()->user()),
            ] : null,
        ]);
    }

    public function send(Request $request, Payment $payment, PaymentReceipt $receipt): RedirectResponse
    {
        $invoice = $payment->invoice ?? abort(404);
        Gate::authorize('view', $invoice);
        abort_if($invoice->isVoid(), 422);

        $data = $request->validate([
            'review' => ['boolean'],
            'google_profile_id' => ['nullable', 'integer'],
            'review_text' => ['nullable', 'string', 'max:1000'],
            ...ChargeController::customerRules(''),
        ]);

        $result = $receipt->send($payment, $data, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('charges.receipt.sent', ['to' => implode(', ', $result['sent'])])]);

        return back();
    }

    /**
     * The Android app authorizes the Square Mobile Payments SDK with these (Charge reader, Pair reader).
     */
    public function readerSession(Request $request, SquareProvider $square): JsonResponse
    {
        Gate::authorize('takeCharges');

        try {
            return response()->json($square->readerSession(currentCompany()))->header('Cache-Control', 'no-store');
        } catch (PaymentProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * The Android app (APK built by GitHub Actions and placed on the server).
     */
    public function androidApk(): HttpResponse|BinaryFileResponse
    {
        $path = (string) config('payments.android_apk_path');
        abort_unless(is_file($path), 404);

        return response()->download($path, 'android.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache',
        ]);
    }
}

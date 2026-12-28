<?php

namespace App\Support\Payments;

use App\Enums\PaymentMethod;
use App\Models\Charge;
use App\Models\Invoice;
use App\Models\User;
use App\Payments\PaymentProviderException;
use App\Payments\Square\SquareProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Checking payment" (December 29 task): the card may have been charged, but the app closed or the connection was lost
 * before the answer came. The next time the screen opens Square is asked: the payment is recorded, or, when Square has
 * none, the charge is let go. Until then the same money cannot be charged again. Must run in a tenant context.
 */
class ChargeRecovery
{
    public const PAID = 'paid';

    public const NONE = 'none';

    public const CHECKING = 'checking';

    /** A payment on its way reaches Square within seconds: only after this long is "no payment" believed. */
    private const SETTLE_SECONDS = 12;

    /** A charge started on a colleague's phone may still be waiting for the card. */
    private const OTHERS_MINUTES = 10;

    public function __construct(
        private readonly SquareProvider $square,
        private readonly ChargeCheckout $checkout,
    ) {}

    /**
     * The card charge without an answer: of this invoice, or (without one) of this person's New charge.
     */
    public static function open(?Invoice $invoice, User $user): ?Charge
    {
        return Charge::query()
            ->where('method', PaymentMethod::CardReader->value)
            ->where('status', Charge::PENDING)
            ->where('created_at', '>=', now()->subDays(2))
            ->when($invoice !== null, fn ($q) => $q->where('invoice_id', $invoice?->id), fn ($q) => $q->whereNull('invoice_id')->where('user_id', $user->id))
            ->latest('id')->first();
    }

    /**
     * @return array{status: 'checking', check_url: string, amount: int, currency: string}|null
     */
    public static function present(?Invoice $invoice, User $user): ?array
    {
        $charge = self::open($invoice, $user);

        return $charge === null ? null : self::checking($charge);
    }

    /**
     * @return array{status: 'checking', check_url: string, amount: int, currency: string}
     */
    public static function checking(Charge $charge): array
    {
        return ['status' => self::CHECKING, 'check_url' => route('charges.check', $charge), 'amount' => $charge->amount, 'currency' => $charge->currency];
    }

    /**
     * Asks Square about the charge: paid (recorded now), none (let go), or checking (ask again in a moment).
     *
     * @param  string|null  $paymentId  The Square payment the phone reported, when it did
     * @return array{status: string, charge: Charge}
     */
    public function check(Charge $charge, User $user, ?string $paymentId = null): array
    {
        $charge->refresh();
        if ($charge->isPaid()) {
            return ['status' => self::PAID, 'charge' => $charge];
        }
        if ($charge->status === Charge::FAILED && $paymentId === null) {
            return ['status' => self::NONE, 'charge' => $charge];
        }

        try {
            $payment = $paymentId !== null ? $this->square->readerPayment($charge, $paymentId) : $this->square->findReaderPayment($charge);
        } catch (PaymentProviderException) {
            return ['status' => self::CHECKING, 'charge' => $charge];
        }

        if ($payment !== null && ($payment['status'] ?? null) === 'COMPLETED') {
            return ['status' => self::PAID, 'charge' => $this->checkout->complete($charge, $payment)];
        }
        if ($payment !== null) {
            return ['status' => self::CHECKING, 'charge' => $charge];
        }

        if ($charge->user_id !== $user->id && $charge->created_at?->gt(now()->subMinutes(self::OTHERS_MINUTES))) {
            return ['status' => self::CHECKING, 'charge' => $charge];
        }

        return DB::transaction(function () use ($charge) {
            $charge = Charge::query()->lockForUpdate()->findOrFail($charge->id);
            if ($charge->isPaid()) {
                return ['status' => self::PAID, 'charge' => $charge];
            }
            if ($charge->checked_at === null || $charge->checked_at->gt(now()->subSeconds(self::SETTLE_SECONDS))) {
                $charge->forceFill(['checked_at' => $charge->checked_at ?? now()])->save();

                return ['status' => self::CHECKING, 'charge' => $charge];
            }
            $this->checkout->fail($charge, 'No payment at Square');

            return ['status' => self::NONE, 'charge' => $charge];
        });
    }

    /**
     * Money by hand on an invoice whose card payment has no answer yet waits for it: the customer never pays twice.
     */
    public function guard(Invoice $invoice, User $user): void
    {
        $charge = self::open($invoice, $user);
        if ($charge !== null && $this->check($charge, $user)['status'] === self::CHECKING) {
            throw ValidationException::withMessages(['amount' => __('charges.checking.wait')]);
        }
    }
}

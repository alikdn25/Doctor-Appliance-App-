<?php

namespace App\Http\Controllers\Payouts;

use App\Actions\Billing\CashLedger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\DocumentRequest;
use App\Models\CashMovement;
use App\Models\Membership;
use App\Support\Billing\MoneyInput;
use App\Support\Locale\Currencies;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * "Cash handed over" (December 26 task, Owner only): the technician gave the Owner the cash they owe, all of it, a part, or more. A
 * wrong entry is undone; it stays in the ledger as reversed.
 */
class CashHandedOverController extends Controller
{
    public function store(Request $request, Membership $membership, CashLedger $cash): RedirectResponse
    {
        TechnicianController::authorizeTechnician($membership);
        $company = currentCompany();
        $today = CarbonImmutable::now($company->timezone);

        $request->replace(MoneyInput::cleanPaths($request->input(), ['amount']));
        // Nothing is required: no amount is all they owe, no date is today.
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'gt:0', DocumentRequest::moneyRule($company->currency)],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'note' => ['nullable', 'string', 'max:500'],
            'request_key' => ['nullable', 'string', 'max:64'],
        ], [], ['amount' => __('payments.fields.amount'), 'date' => __('payouts.paid_on')]);

        $cash->deposit(
            $membership,
            isset($data['amount']) ? Currencies::toMinor((string) $data['amount'], $company->currency) : null,
            isset($data['date']) ? CarbonImmutable::parse($data['date']) : $today,
            $data['note'] ?? null,
            $request->user(),
            $data['request_key'] ?? null,
        );
        Inertia::flash('toast', ['type' => 'success', 'message' => __('cash.handed_over.saved')]);

        return back();
    }

    public function destroy(Request $request, Membership $membership, CashMovement $movement, CashLedger $cash): RedirectResponse
    {
        TechnicianController::authorizeTechnician($membership);
        abort_unless($movement->user_id === $membership->user_id && $movement->type === CashMovement::DEPOSIT, 404);

        $cash->reverse($movement, __('cash.handed_over.undone'), $request->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('cash.handed_over.undone')]);

        return back();
    }
}

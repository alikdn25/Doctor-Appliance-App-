<?php

namespace App\Http\Controllers\Jobs;

use App\Http\Controllers\Controller;
use App\Models\ServiceJob;
use App\Support\Ai\BookingTextParser;
use App\Support\Customers\PhoneMatches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * "Paste from message" on Book customer: the pasted text split into the form's fields, and the customer from the
 * book when the payer's phone is already known.
 */
class BookingTextController extends Controller
{
    public function __invoke(Request $request, BookingTextParser $parser): JsonResponse
    {
        Gate::authorize('book', ServiceJob::class);

        $text = $request->validate(['text' => ['required', 'string', 'max:5000']])['text'];
        $result = $parser->parse($text, currentCompany(), $request->user());
        // The one customer the phone stands for (a technician: by the whole number only). Another name on a saved
        // phone (a tenant calling from the landlord's number) is nobody yet: the form shows "Already a customer".
        $known = PhoneMatches::read(['phone' => $result['fields']['phone']] + $result['fields'], null, $request->user())['customer'] ?? null;

        return response()->json([
            ...$result,
            'customer' => $known !== null ? JobController::customerOption($known, $request->user()) : null,
        ]);
    }
}

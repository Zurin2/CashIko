<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Request;

/**
 * PayMongo webhook — the only place a real integration confirms money.
 *
 * Mock mode accepts a minimal body:
 *   { "reference": "cs_mock_x", "status": "paid" }
 * or the real event shape:
 *   { "data": { "attributes": { "reference_number": "...",
 *       "status": "paid" } } }
 *
 * When switching to live keys, verify the `PayMongo-Signature` header against
 * PAYMONGO_WEBHOOK_SECRET here before trusting the payload.
 */
class PayMongoWebhookController extends Controller
{
    public function __invoke(Request $request, SubscriptionService $subscriptions)
    {
        // Live PayMongo calls must be signature-verified before they can grant
        // a plan. Until that is implemented, only the mock flow is accepted —
        // otherwise anyone who learns a reference could mark it paid.
        abort_unless(config('services.paymongo.mode', 'mock') === 'mock', 501,
            'Live PayMongo webhooks need signature verification before they can be enabled.');

        $payload = $request->json()->all();

        $reference = data_get($payload, 'data.attributes.reference_number')
            ?: data_get($payload, 'reference');
        $status = data_get($payload, 'data.attributes.status')
            ?: data_get($payload, 'status');

        abort_if(! $reference || ! $status, 422, 'Missing reference or status.');

        $payment = Payment::query()->where('reference', $reference)->firstOrFail();

        if (in_array($status, ['paid', 'succeeded'], true)) {
            $subscriptions->apply(
                $payment->business,
                $payment,
                data_get($payload, 'data.id') ?: $payment->gateway_ref,
            );
        } elseif (in_array($status, ['failed', 'canceled'], true) && $payment->status === 'pending') {
            $payment->update(['status' => $status]);
        }

        return response()->json(['ok' => true]);
    }
}

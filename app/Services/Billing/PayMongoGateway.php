<?php

namespace App\Services\Billing;

use App\Models\Payment;

/**
 * PayMongo adapter — mock today, real integration behind the same calls.
 *
 * The rest of the app only knows "create a checkout" and "confirm it". In
 * mock mode the checkout lives on our own /billing/gateway page so the demo
 * can complete a payment end to end without network access or API keys.
 *
 * Real integration:
 *   POST https://api.paymongo.com/v1/checkout_sessions
 *   Authorization: Basic base64(PAYMONGO_SECRET_KEY:)
 *   body: { data: { attributes: { line_items, payment_method_types,
 *           success_url, cancel_url, reference_number } } }
 *   -> attributes.checkout_url, attributes.id
 *
 * The webhook (PayMongoWebhookController) is already wired for the real
 * `checkout_session.payment.paid` event shape.
 */
class PayMongoGateway
{
    public function isMock(): bool
    {
        return config('services.paymongo.mode', 'mock') === 'mock';
    }

    /**
     * @return array{id: string, checkout_url: string}
     */
    public function createCheckout(Payment $payment): array
    {
        return [
            'id' => 'cs_'.$payment->reference,
            'checkout_url' => route('billing.gateway', $payment),
        ];
    }

    /** Mock authorization. The real flow only ever learns this from a webhook. */
    public function authorize(Payment $payment): string
    {
        return 'pay_mock_'.substr(sha1($payment->reference.config('app.key')), 0, 24);
    }
}

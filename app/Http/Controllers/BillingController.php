<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\Billing\PayMongoGateway;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Mock PayMongo checkout, prorated upgrades and downgrade scheduling. */
class BillingController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function show(Request $request, string $plan)
    {
        abort_unless(array_key_exists($plan, config('plans.prices')), 404);

        $business = $request->user()->business;
        $promo = trim((string) $request->query('promo', ''));

        $methods = collect(config('plans.methods'))
            ->map(fn ($method, $code) => ['code' => $code] + $method)
            ->values();

        return Inertia::render('Billing/Checkout', [
            'quote' => $this->subscriptions->quote($business, $plan, $promo ?: null),
            'methods' => $methods,
            'summary' => $this->subscriptions->summary($business),
            'mock' => app(PayMongoGateway::class)->isMock(),
            'promoInput' => $promo,
        ]);
    }

    public function checkout(Request $request)
    {
        $data = $request->validate([
            'plan' => 'required|in:basic,premium',
            'method' => 'required|in:'.implode(',', array_keys(config('plans.methods'))),
            'promo' => 'nullable|string|max:40',
        ]);

        $business = $request->user()->business;
        $quote = $this->subscriptions->quote($business, $data['plan'], $data['promo'] ?? null);

        if ($quote['is_downgrade']) {
            return redirect()->route('pricing.index')
                ->with('error', __('Downgrades apply at the end of your current cycle.'));
        }

        $payment = $this->subscriptions->start(
            $business,
            $data['plan'],
            $data['method'],
            $data['promo'] ?? null,
        );

        if ($payment->isPaid()) {
            return redirect()->route('billing.receipt', $payment);
        }

        // A 100%-off promo does not need a gateway round-trip.
        if ((float) $payment->amount <= 0) {
            $paid = $this->subscriptions->apply($business, $payment, 'free_promo');

            return redirect()->route('billing.receipt', $paid)
                ->with('success', __('Promo applied. Your new plan is active.'));
        }

        $gateway = app(PayMongoGateway::class)->createCheckout($payment);
        $payment->update(['gateway_ref' => $gateway['id']]);

        return redirect()->to($gateway['checkout_url']);
    }

    /** The mock "PayMongo-hosted" page. */
    public function gateway(Request $request, Payment $payment)
    {
        $this->owned($request, $payment);

        if ($payment->isPaid()) {
            return redirect()->route('billing.receipt', $payment);
        }

        return Inertia::render('Billing/Gateway', [
            'payment' => $this->paymentProps($payment),
            'method' => config("plans.methods.{$payment->method}"),
            'mock' => app(PayMongoGateway::class)->isMock(),
        ]);
    }

    public function authorizePayment(Request $request, Payment $payment)
    {
        $this->owned($request, $payment);
        $business = $request->user()->business;

        if ($payment->isPaid()) {
            return redirect()->route('billing.receipt', $payment);
        }

        if ($payment->status !== 'pending') {
            return redirect()->route('pricing.index')
                ->with('error', __('This checkout is no longer payable. Start a new one.'));
        }

        $gatewayRef = app(PayMongoGateway::class)->authorize($payment);
        $paid = $this->subscriptions->apply($business, $payment, $gatewayRef);

        return redirect()->route('billing.receipt', $paid)
            ->with('success', __('Payment received. Your new plan is active.'));
    }

    public function cancel(Request $request, Payment $payment)
    {
        $this->owned($request, $payment);

        if ($payment->status === 'pending') {
            $payment->update(['status' => 'canceled']);
        }

        return redirect()->route('pricing.index')->with('error', __('Payment canceled. Nothing was charged.'));
    }

    public function receipt(Request $request, Payment $payment)
    {
        $this->owned($request, $payment);

        if (! $payment->isPaid()) {
            return redirect()->route('billing.gateway', $payment);
        }

        return Inertia::render('Billing/Receipt', [
            'payment' => $this->paymentProps($payment),
            'subscription' => $payment->subscription
                ? $this->subscriptions->subscriptionProps($payment->subscription)
                : null,
        ]);
    }

    public function downgrade(Request $request)
    {
        $business = $request->user()->business;
        $before = $this->subscriptions->active($business);

        $this->subscriptions->scheduleDowngrade($business, 'basic');

        $message = $before
            ? __('Basic starts on :date. You keep Premium until then.', ['date' => $before->current_period_end->format('M j, Y')])
            : __('Plan changed to Basic.');

        return redirect()->route('pricing.index')->with('success', $message);
    }

    public function cancelDowngrade(Request $request)
    {
        $this->subscriptions->cancelScheduledChange($request->user()->business);

        return redirect()->route('pricing.index')->with('success', __('Downgrade canceled. Your plan stays as it is.'));
    }

    /** Settings action: reset to Basic now. Subscribing again goes through checkout. */
    public function resetPlan(Request $request)
    {
        $this->subscriptions->resetPlan($request->user()->business);

        return redirect()->to('/settings')
            ->with('success', __('Plan reset to Basic. Subscribe again through checkout when you are ready.'));
    }

    private function owned(Request $request, Payment $payment): void
    {
        abort_unless($payment->business_id === $request->user()->business?->id, 404);
    }

    private function paymentProps(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'reference' => $payment->reference,
            'plan' => $payment->plan,
            'method' => $payment->method,
            'method_label' => config("plans.methods.{$payment->method}.label", ucfirst($payment->method)),
            'currency' => $payment->currency,
            'price' => (float) $payment->price,
            'credit' => (float) $payment->credit,
            'discount' => (float) $payment->discount,
            'trial_days' => (int) $payment->trial_days,
            'period_days' => (int) data_get($payment->meta, 'period_days', config('plans.period_days', 30)),
            'promo_code' => $payment->promoCode?->code,
            'amount' => (float) $payment->amount,
            'status' => $payment->status,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'starts_at' => $payment->subscription?->current_period_start?->toDateString()
                ?? data_get($payment->meta, 'starts_at'),
            'ends_at' => $payment->subscription?->current_period_end?->toDateString()
                ?? data_get($payment->meta, 'ends_at'),
        ];
    }
}

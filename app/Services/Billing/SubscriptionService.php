<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prorated plan changes.
 *
 * The rule from the billing spec: an upgrade charges one full new period minus
 * the unused value of the active period, then resets the cycle to "now". The
 * old subscription row is closed, never edited, so every receipt stays
 * explainable. Downgrades are scheduled and applied when the paid period ends.
 * Promo discounts come off the net amount and can add free days to the period.
 */
class SubscriptionService
{
    public function __construct(private PromoService $promos) {}

    public function price(string $plan): float
    {
        return (float) config("plans.prices.$plan", 0);
    }

    public function periodDays(): int
    {
        return (int) config('plans.period_days', 30);
    }

    /** The active paid period, after resolving anything that already lapsed. */
    public function active(Business $business): ?Subscription
    {
        $this->sync($business);

        return $business->subscriptions()
            ->where('status', 'active')
            ->where('current_period_end', '>', now())
            ->first();
    }

    public function credit(Subscription $subscription, ?Carbon $now = null): float
    {
        $now = $now ?: now();
        $start = $subscription->current_period_start->getTimestamp();
        $end = $subscription->current_period_end->getTimestamp();
        $total = $end - $start;

        if ($total <= 0) {
            return 0.0;
        }

        $remaining = max(0, $end - $now->getTimestamp());

        return round((float) $subscription->price * ($remaining / $total), 2);
    }

    /**
     * Read-only checkout preview. Never writes; the payment page calls this
     * before the owner confirms.
     */
    public function quote(Business $business, string $plan, ?string $promoCode = null): array
    {
        $active = $this->active($business);
        $price = $this->price($plan);
        $now = now();

        $isRenewal = $active !== null && $active->plan === $plan;
        $isDowngrade = $active !== null && ! $isRenewal && $price < (float) $active->price;

        // No credit for a renewal (you are buying the next period in full) and
        // none for a downgrade (that is scheduled, not charged today).
        $credit = 0.0;
        if ($active && ! $isRenewal && ! $isDowngrade) {
            $credit = $this->credit($active, $now);
        }

        $net = round(max(0, $price - $credit), 2);

        // A renewal buys the period after the current one; paying early must
        // not throw away the days already paid for. An upgrade starts now.
        $startsAt = $now->copy();
        if ($isRenewal && $active && $active->current_period_end->isFuture()) {
            $startsAt = $active->current_period_end->copy();
        }

        // The promo discount applies to the net amount, never to money already
        // credited back as unused time.
        $resolved = $this->promos->resolve($business, $promoCode);
        $discount = $resolved['promo'] ? $resolved['promo']->discountFor($net) : 0.0;
        $bonusDays = (int) ($resolved['promo']?->trial_days ?? 0);
        $due = round(max(0, $net - $discount), 2);
        $ends = $startsAt->copy()->addDays($this->periodDays() + $bonusDays);

        return [
            'plan' => $plan,
            'label' => config("plans.labels.$plan", ucfirst($plan)),
            'currency' => config('plans.currency', 'PHP'),
            'price' => round($price, 2),
            'credit' => $credit,
            'net' => $net,
            'discount' => $discount,
            'due' => $due,
            'period_days' => $this->periodDays(),
            'bonus_days' => $bonusDays,
            'starts_at' => $startsAt->toDateString(),
            'ends_at' => $ends->toDateString(),
            'remaining_days' => $active ? max(0, (int) ceil($now->diffInSeconds($active->current_period_end, false) / 86400)) : 0,
            'is_renewal' => $isRenewal,
            'is_downgrade' => $isDowngrade,
            'promo' => $this->promos->props($resolved['promo'], $discount),
            'promo_error' => $resolved['error'],
            'promo_code' => $resolved['code'],
            'active' => $active ? $this->subscriptionProps($active) : null,
        ];
    }

    /**
     * Starts (or resumes) a checkout. The idempotency key is stable for
     * "this business, this billing cycle, this plan", so a retry or double-click
     * returns the same pending payment instead of charging twice. When no period
     * is active, the most recent subscription anchors the key: a paid row from a
     * closed cycle (expired, reset) can never be replayed as the next checkout.
     */
    public function start(Business $business, string $plan, string $method, ?string $promoCode = null): Payment
    {
        $quote = $this->quote($business, $plan, $promoCode);

        if ($quote['promo_error']) {
            throw ValidationException::withMessages(['promo' => $quote['promo_error']]);
        }

        $active = $this->active($business);

        $cycleAnchor = $active?->id
            ?? $business->subscriptions()->latest('id')->value('id')
            ?? 'none';

        $key = sha1(implode('|', [
            $business->user_id,
            $cycleAnchor,
            $active?->current_period_end?->getTimestamp() ?? '0',
            $plan,
        ]));

        $existing = $business->payments()->where('idempotency_key', $key)->first();

        if ($existing && in_array($existing->status, ['pending', 'paid'], true)) {
            return $existing;
        }

        $attributes = [
            'reference' => 'cs_mock_'.Str::lower(Str::random(20)),
            'gateway' => 'paymongo_mock',
            'gateway_ref' => null,
            'plan' => $plan,
            'method' => $method,
            'currency' => $quote['currency'],
            'price' => $quote['price'],
            'credit' => $quote['credit'],
            'discount' => $quote['discount'],
            'trial_days' => $quote['bonus_days'],
            'promo_code_id' => $quote['promo']['id'] ?? null,
            'amount' => $quote['due'],
            'status' => 'pending',
            'subscription_id' => null,
            'paid_at' => null,
            'meta' => [
                'period_days' => $quote['period_days'],
                'bonus_days' => $quote['bonus_days'],
                'promo_code' => $quote['promo']['code'] ?? null,
                'starts_at' => $quote['starts_at'],
                'ends_at' => $quote['ends_at'],
                'is_renewal' => $quote['is_renewal'],
                'previous_subscription_id' => $active?->id,
            ],
        ];

        // A canceled or failed attempt can be retried. Reusing the row keeps
        // one checkout history and one idempotency key for the same intent.
        if ($existing) {
            $existing->update($attributes);

            return $existing->fresh();
        }

        return $business->payments()->create($attributes + ['idempotency_key' => $key]);
    }

    /**
     * Confirms payment and performs the upgrade in one transaction:
     * close old period, open a new one at now, switch the plan, reset quotas
     * (CashIko has no metered counters, so the plan switch is the whole reset).
     */
    public function apply(Business $business, Payment $payment, ?string $gatewayRef = null): Payment
    {
        // Close a period that lapsed while the checkout page sat open, so it
        // is not mislabelled as "upgraded" (and so its downgrade lands).
        $this->sync($business);

        $paid = DB::transaction(function () use ($business, $payment, $gatewayRef) {
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === 'paid') {
                return $locked;
            }

            $now = now();
            $meta = $locked->meta ?: [];
            $isRenewal = (bool) ($meta['is_renewal'] ?? false);

            $active = $business->subscriptions()
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            // A renewal extends from the paid period's end; an upgrade resets
            // the cycle to now because the unused value was credited.
            $start = $now->copy();
            if ($active) {
                if ($isRenewal && $active->current_period_end->isFuture()) {
                    $start = $active->current_period_end->copy();
                }

                $active->update(['status' => 'upgraded', 'ended_at' => $now]);
            }

            $subscription = $business->subscriptions()->create([
                'plan' => $locked->plan,
                'price' => $locked->price,
                'status' => 'active',
                'current_period_start' => $start,
                'current_period_end' => $start->copy()->addDays($this->periodDays() + (int) $locked->trial_days),
            ]);

            $business->update(['plan' => $locked->plan]);

            $meta['applied_at'] = $now->toIso8601String();

            $locked->update([
                'status' => 'paid',
                'paid_at' => $now,
                'subscription_id' => $subscription->id,
                'gateway_ref' => $gatewayRef ?: $locked->gateway_ref,
                'meta' => $meta,
            ]);

            return $locked->fresh();
        });

        // Count the promo only after money is confirmed (or a free promo is
        // applied). Repeating this is a no-op.
        $this->promos->redeem($business, $paid);

        return $paid;
    }

    /** Downgrades take effect at period end; the paid plan stays until then. */
    public function scheduleDowngrade(Business $business, string $plan = 'basic'): void
    {
        $active = $this->active($business);

        if (! $active) {
            $business->update(['plan' => $plan]);

            return;
        }

        if ((float) $this->price($plan) >= (float) $active->price) {
            return;
        }

        $active->update(['scheduled_plan' => $plan]);
    }

    public function cancelScheduledChange(Business $business): void
    {
        $business->subscriptions()
            ->where('status', 'active')
            ->update(['scheduled_plan' => null]);
    }

    /**
     * Settings "Reset plan": drop to Basic now instead of at cycle end.
     *
     * The paid period is closed for audit, any scheduled change is cleared,
     * and abandoned checkouts are canceled so the only way back to a paid plan
     * is a fresh checkout. Remaining paid days are forfeited by design — the
     * confirmation on the Settings page spells that out.
     */
    public function resetPlan(Business $business): void
    {
        $this->sync($business);

        DB::transaction(function () use ($business) {
            $now = now();

            $business->subscriptions()
                ->where('status', 'active')
                ->update([
                    'status' => 'canceled',
                    'ended_at' => $now,
                    'scheduled_plan' => null,
                ]);

            $business->payments()
                ->where('status', 'pending')
                ->update(['status' => 'canceled']);

            $business->update(['plan' => 'basic']);
        });
    }

    /**
     * Lazy cycle-end processing: apply a scheduled downgrade, or let a lapsed
     * subscription fall back to Basic. Renovation is not auto-charged in the
     * mock flow, so the presentation never invents a payment.
     */
    public function sync(Business $business): void
    {
        $active = $business->subscriptions()->where('status', 'active')->first();

        if (! $active || $active->current_period_end->isFuture()) {
            return;
        }

        DB::transaction(function () use ($business, $active) {
            $locked = Subscription::query()->whereKey($active->getKey())->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'active' || $locked->current_period_end->isFuture()) {
                return;
            }

            $locked->update(['status' => 'expired', 'ended_at' => $locked->current_period_end]);

            if ($locked->scheduled_plan) {
                $start = $locked->current_period_end->copy();
                $business->update(['plan' => $locked->scheduled_plan]);
                $business->subscriptions()->create([
                    'plan' => $locked->scheduled_plan,
                    'price' => $this->price($locked->scheduled_plan),
                    'status' => 'active',
                    'current_period_start' => $start,
                    'current_period_end' => $start->copy()->addDays($this->periodDays()),
                ]);
            } else {
                $business->update(['plan' => 'basic']);
            }
        });
    }

    /** Pricing page props: one call, no N+1 across plans. */
    public function summary(Business $business): array
    {
        $active = $this->active($business);

        return [
            'plan' => $business->plan,
            'subscription' => $active ? $this->subscriptionProps($active) : null,
            'scheduled_plan' => $active?->scheduled_plan,
        ];
    }

    public function subscriptionProps(Subscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'plan' => $subscription->plan,
            'price' => (float) $subscription->price,
            'starts_at' => $subscription->current_period_start->toDateString(),
            'ends_at' => $subscription->current_period_end->toDateString(),
            'scheduled_plan' => $subscription->scheduled_plan,
        ];
    }
}

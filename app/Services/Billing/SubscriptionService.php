<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Prorated plan changes.
 *
 * The rule from the billing spec: an upgrade charges one full new period minus
 * the unused value of the active period, then resets the cycle to "now". The
 * old subscription row is closed, never edited, so every receipt stays
 * explainable. Downgrades are scheduled and applied when the paid period ends.
 */
class SubscriptionService
{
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
    public function quote(Business $business, string $plan): array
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

        $due = round(max(0, $price - $credit), 2);

        return [
            'plan' => $plan,
            'label' => config("plans.labels.$plan", ucfirst($plan)),
            'currency' => config('plans.currency', 'PHP'),
            'price' => round($price, 2),
            'credit' => $credit,
            'due' => $due,
            'period_days' => $this->periodDays(),
            'starts_at' => $now->toDateString(),
            'ends_at' => $now->copy()->addDays($this->periodDays())->toDateString(),
            'remaining_days' => $active ? max(0, (int) ceil($now->diffInSeconds($active->current_period_end, false) / 86400)) : 0,
            'is_renewal' => $isRenewal,
            'is_downgrade' => $isDowngrade,
            'active' => $active ? $this->subscriptionProps($active) : null,
        ];
    }

    /**
     * Starts (or resumes) a checkout. The idempotency key is stable for
     * "this user, this active period, this plan", so a retry or double-click
     * returns the same pending payment instead of charging twice.
     */
    public function start(Business $business, string $plan, string $method): Payment
    {
        $quote = $this->quote($business, $plan);
        $active = $this->active($business);

        $key = sha1(implode('|', [
            $business->user_id,
            $active?->id ?? 'none',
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
            'amount' => $quote['due'],
            'status' => 'pending',
            'subscription_id' => null,
            'paid_at' => null,
            'meta' => [
                'period_days' => $quote['period_days'],
                'starts_at' => $quote['starts_at'],
                'ends_at' => $quote['ends_at'],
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

        return DB::transaction(function () use ($business, $payment, $gatewayRef) {
            $locked = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === 'paid') {
                return $locked;
            }

            $now = now();

            $active = $business->subscriptions()
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($active) {
                $active->update(['status' => 'upgraded', 'ended_at' => $now]);
            }

            $subscription = $business->subscriptions()->create([
                'plan' => $locked->plan,
                'price' => $locked->price,
                'status' => 'active',
                'current_period_start' => $now,
                'current_period_end' => $now->copy()->addDays($this->periodDays()),
            ]);

            $business->update(['plan' => $locked->plan]);

            $meta = $locked->meta ?: [];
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

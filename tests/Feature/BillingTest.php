<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Mock PayMongo checkout + prorated upgrade rules from the billing spec.
 *
 * Every test freezes time: proration is calculated in seconds, so "15 of 30
 * days left" must be exact rather than a few microseconds short.
 */
class BillingTest extends TestCase
{
    use RefreshDatabase;

    private function onboard(): Business
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/onboarding', [
            'name' => 'Tindahan ni Aling Nena',
            'type' => 'Sari-sari store',
            'location' => 'Cagayan de Oro',
            'multiBranch' => true,
            'extraBranches' => ['Stall 2 - Palengke'],
        ])->assertRedirect('/home');

        return $user->business()->first();
    }

    private function subscription(Business $business, string $plan, Carbon $start, Carbon $end, float $price): Subscription
    {
        return $business->subscriptions()->create([
            'plan' => $plan,
            'price' => $price,
            'status' => 'active',
            'current_period_start' => $start,
            'current_period_end' => $end,
        ]);
    }

    public function test_checkout_preview_charges_full_price_without_an_active_period(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)
            ->get('/billing/checkout/premium')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Checkout')
                ->where('quote.plan', 'premium')
                ->where('quote.credit', fn ($value) => (float) $value === 0.0)
                ->where('quote.due', fn ($value) => (float) $value === 199.0));

        $this->actingAs($business->owner)->get('/billing/checkout/free')->assertNotFound();
    }

    public function test_same_day_upgrade_credits_the_full_unused_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $old = $this->subscription($business, 'basic', now(), now()->copy()->addDays(30), 99.0);

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertSame(99.0, $payment->credit);
        $this->assertSame(100.0, $payment->amount);

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $business->refresh();
        $this->assertSame('premium', $business->plan);
        $this->assertSame('upgraded', $old->fresh()->status);
        $this->assertNotNull($old->fresh()->ended_at);
        $this->assertSame('paid', $payment->fresh()->status);

        $active = $business->subscriptions()->where('status', 'active')->firstOrFail();
        $this->assertSame('premium', $active->plan);
        $this->assertSame(199.0, $active->price);
        $this->assertTrue($active->current_period_start->equalTo(now()));
        $this->assertTrue($active->current_period_end->equalTo(now()->copy()->addDays(30)));
    }

    public function test_mid_cycle_upgrade_credits_half_the_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $this->subscription($business, 'basic', now()->copy()->subDays(15), now()->copy()->addDays(15), 99.0);

        $quote = app(SubscriptionService::class)->quote($business->fresh(), 'premium');

        $this->assertSame(49.5, $quote['credit']);
        $this->assertSame(149.5, $quote['due']);
        $this->assertSame(15, $quote['remaining_days']);
        $this->assertFalse($quote['is_downgrade']);
    }

    public function test_late_cycle_upgrade_credits_only_the_remaining_days(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $this->subscription($business, 'basic', now()->copy()->subDays(27), now()->copy()->addDays(3), 99.0);

        $quote = app(SubscriptionService::class)->quote($business->fresh(), 'premium');

        $this->assertSame(9.9, $quote['credit']);
        $this->assertSame(189.1, $quote['due']);
    }

    public function test_renewal_extends_from_the_current_period_end_instead_of_resetting_it(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $old = $this->subscription($business, 'premium', now()->copy()->subDays(15), now()->copy()->addDays(15), 199.0);

        $quote = app(SubscriptionService::class)->quote($business->fresh(), 'premium');

        $this->assertSame(0.0, $quote['credit']);
        $this->assertSame(199.0, $quote['due']);
        $this->assertSame(now()->copy()->addDays(15)->toDateString(), $quote['starts_at']);
        $this->assertSame(now()->copy()->addDays(45)->toDateString(), $quote['ends_at']);

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $new = $business->subscriptions()->where('status', 'active')->firstOrFail();
        $this->assertSame('premium', $new->plan);
        $this->assertTrue($new->current_period_start->equalTo(now()->copy()->addDays(15)));
        $this->assertTrue($new->current_period_end->equalTo(now()->copy()->addDays(45)));
        $this->assertSame('upgraded', $old->fresh()->status);
    }

    public function test_downgrade_is_scheduled_and_applied_at_the_end_of_the_cycle(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $old = $this->subscription($business, 'premium', now(), now()->copy()->addDays(30), 199.0);

        $this->actingAs($business->owner)->post('/billing/downgrade')->assertRedirect('/pricing');

        $this->assertSame('premium', $business->fresh()->plan);
        $this->assertSame('basic', $old->fresh()->scheduled_plan);

        $this->travelTo(now()->copy()->addDays(30)->addMinute());
        $this->actingAs($business->owner)->get('/pricing')->assertOk();

        $this->assertSame('basic', $business->fresh()->plan);
        $this->assertSame('expired', $old->fresh()->status);
        $active = $business->subscriptions()->where('status', 'active')->firstOrFail();
        $this->assertSame('basic', $active->plan);
    }

    public function test_canceled_checkout_keeps_the_old_plan(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'maya'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/cancel")
            ->assertRedirect('/pricing');

        $this->assertSame('canceled', $payment->fresh()->status);
        $this->assertSame('basic', $business->fresh()->plan);
        $this->assertSame(0, $business->subscriptions()->where('status', 'active')->count());
    }

    public function test_double_checkout_reuses_the_same_pending_payment(): void    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();

        $first = $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash']);
        $second = $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash']);

        $first->assertRedirect();
        $second->assertRedirect();
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_webhook_confirms_payment_once_and_activates_the_plan(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'card'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $event = ['reference' => $payment->reference, 'status' => 'paid'];

        $this->postJson('/webhooks/paymongo', $event)->assertOk();
        $this->postJson('/webhooks/paymongo', $event)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('premium', $business->fresh()->plan);
        $this->assertSame(1, $business->subscriptions()->where('status', 'active')->count());
        $this->assertSame(1, Payment::query()->where('status', 'paid')->count());
    }

    public function test_authorizing_the_same_payment_twice_does_not_create_a_second_subscription(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, $business->subscriptions()->count());
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_failed_webhook_leaves_the_original_subscription_intact(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $old = $this->subscription($business, 'basic', now(), now()->copy()->addDays(30), 99.0);

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $this->postJson('/webhooks/paymongo', [
            'reference' => $payment->reference,
            'status' => 'failed',
        ])->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('basic', $business->fresh()->plan);
        $this->assertSame('active', $old->fresh()->status);
        $this->assertSame(1, $business->subscriptions()->count());
    }

    public function test_a_canceled_checkout_can_be_retried_with_the_same_row(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/cancel")
            ->assertRedirect('/pricing');

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'maya'])
            ->assertRedirect();

        $retry = $payment->fresh();
        $this->assertSame($payment->id, $retry->id);
        $this->assertSame('pending', $retry->status);
        $this->assertSame('maya', $retry->method);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_settings_reset_drops_to_basic_now_and_closes_the_paid_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $old = $this->subscription($business, 'premium', now(), now()->copy()->addDays(30), 199.0);
        $old->update(['scheduled_plan' => 'basic']);

        // An abandoned checkout must not survive the reset.
        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();
        $pending = Payment::query()->firstOrFail();

        $this->actingAs($business->owner)
            ->post('/billing/plan/reset')
            ->assertRedirect('/settings')
            ->assertSessionHas('success');

        $business->refresh();
        $this->assertSame('basic', $business->plan);
        $this->assertSame('canceled', $old->fresh()->status);
        $this->assertTrue($old->fresh()->ended_at->equalTo(now()));
        $this->assertNull($old->fresh()->scheduled_plan);
        $this->assertSame('canceled', $pending->fresh()->status);
        $this->assertSame(0, $business->subscriptions()->where('status', 'active')->count());
    }

    public function test_resubscribing_after_a_reset_goes_through_checkout_and_payment(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $this->subscription($business, 'premium', now()->copy()->subDays(10), now()->copy()->addDays(20), 199.0);

        $this->actingAs($business->owner)->post('/billing/plan/reset')->assertRedirect('/settings');

        // No free reactivation: a reset plan pays full price through checkout.
        $this->actingAs($business->owner)
            ->get('/billing/checkout/premium')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('quote.credit', fn ($value) => (float) $value === 0.0)
                ->where('quote.due', fn ($value) => (float) $value === 199.0));

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash'])
            ->assertRedirect();

        $this->assertSame('basic', $business->fresh()->plan);

        $payment = Payment::query()->where('status', 'pending')->firstOrFail();
        $this->assertSame(199.0, $payment->amount);

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $this->assertSame('premium', $business->fresh()->plan);
        $this->assertSame('premium', $business->subscriptions()->where('status', 'active')->firstOrFail()->plan);
    }

    public function test_settings_page_exposes_the_current_plan_for_the_reset_card(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $this->subscription($business, 'premium', now(), now()->copy()->addDays(30), 199.0);

        $this->actingAs($business->owner)
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('billing.plan', 'premium')
                ->where('billing.subscription.plan', 'premium')
                ->where('billing.subscription.ends_at', now()->copy()->addDays(30)->toDateString())
                ->where('billing.scheduled_plan', null));
    }

    public function test_buying_again_after_a_reset_starts_a_new_gateway_not_the_old_receipt(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();

        // First purchase, no promo: pay Basic through the gateway.
        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'basic', 'method' => 'gcash'])
            ->assertRedirect();
        $first = Payment::query()->where('status', 'pending')->firstOrFail();
        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$first->id}/authorize")
            ->assertRedirect("/billing/receipt/{$first->id}");
        $this->assertSame('paid', $first->fresh()->status);

        // Reset back to Basic, then buy the same plan again.
        $this->actingAs($business->owner)->post('/billing/plan/reset')->assertRedirect('/settings');

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'basic', 'method' => 'gcash'])
            ->assertRedirect();

        $second = Payment::query()->where('status', 'pending')->firstOrFail();

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(99.0, $second->amount);

        $this->actingAs($business->owner)
            ->get("/billing/gateway/{$second->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Billing/Gateway'));
    }
}

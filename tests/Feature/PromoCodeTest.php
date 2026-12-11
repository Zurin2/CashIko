<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Payment;
use App\Models\PromoRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use App\Models\PromoCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Promo codes: a discount on the net amount plus optional bonus days.
 *
 * The discount is always calculated after the unused-time credit, so a promo
 * never gives money back for days the shop already paid for.
 */
class PromoCodeTest extends TestCase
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

    private function promo(array $attributes = []): PromoCode
    {
        return PromoCode::query()->create(array_merge([
            'code' => 'SAVE10',
            'description' => 'Launch discount',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'trial_days' => 0,
            'is_active' => true,
        ], $attributes));
    }

    public function test_percent_promo_discounts_the_net_after_credit_and_extends_the_period(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $this->subscription($business, 'basic', now()->copy()->subDays(15), now()->copy()->addDays(15), 99.0);
        $this->promo(['discount_value' => 10, 'trial_days' => 7]);

        $quote = app(SubscriptionService::class)->quote($business->fresh(), 'premium', ' save10 ');

        $this->assertSame(49.5, $quote['credit']);
        $this->assertSame(149.5, $quote['net']);
        $this->assertSame(14.95, $quote['discount']);
        $this->assertSame(134.55, $quote['due']);
        $this->assertSame(7, $quote['bonus_days']);
        $this->assertSame('SAVE10', $quote['promo']['code']);
        $this->assertNull($quote['promo_error']);

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash', 'promo' => 'save10'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertSame(49.5, $payment->credit);
        $this->assertSame(14.95, $payment->discount);
        $this->assertSame(134.55, $payment->amount);
        $this->assertSame(7, $payment->trial_days);
        $this->assertNotNull($payment->promo_code_id);

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $subscription = $business->subscriptions()->where('status', 'active')->firstOrFail();
        $this->assertSame('premium', $subscription->plan);
        $this->assertTrue($subscription->current_period_end->equalTo(now()->copy()->addDays(37)));

        $this->assertSame(1, PromoRedemption::query()->count());
        $this->assertSame(1, PromoCode::query()->firstOrFail()->redemptions_count);
    }

    public function test_a_full_discount_activates_without_a_gateway_round_trip(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $this->promo([
            'code' => 'FREE100',
            'discount_type' => 'fixed',
            'discount_value' => 199,
            'trial_days' => 3,
        ]);

        $response = $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash', 'promo' => 'FREE100']);

        $payment = Payment::query()->firstOrFail();
        $response->assertRedirect("/billing/receipt/{$payment->id}");

        $this->assertSame('paid', $payment->status);
        $this->assertSame(0.0, $payment->amount);
        $this->assertSame('free_promo', $payment->gateway_ref);
        $this->assertSame('premium', $business->fresh()->plan);

        $subscription = $business->subscriptions()->where('status', 'active')->firstOrFail();
        $this->assertTrue($subscription->current_period_end->equalTo(now()->copy()->addDays(33)));
    }

    public function test_a_business_cannot_use_the_same_promo_twice(): void
    {
        $business = $this->onboard();
        $this->promo();

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash', 'promo' => 'SAVE10'])
            ->assertRedirect();

        $payment = Payment::query()->firstOrFail();

        $this->actingAs($business->owner)
            ->post("/billing/gateway/{$payment->id}/authorize")
            ->assertRedirect("/billing/receipt/{$payment->id}");

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash', 'promo' => 'SAVE10'])
            ->assertSessionHasErrors('promo');

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, PromoRedemption::query()->count());
    }

    public function test_inactive_and_unknown_codes_are_rejected_with_a_readable_error(): void
    {
        $business = $this->onboard();
        $this->promo(['is_active' => false]);

        $this->actingAs($business->owner)
            ->get('/billing/checkout/premium?promo=SAVE10')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('quote.promo', null)
                ->where('quote.promo_error', fn ($value) => is_string($value) && $value !== ''));

        $this->actingAs($business->owner)
            ->get('/billing/checkout/premium?promo=NOPE')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('quote.promo', null)
                ->where('quote.promo_error', fn ($value) => is_string($value) && $value !== ''));

        $this->actingAs($business->owner)
            ->post('/billing/checkout', ['plan' => 'premium', 'method' => 'gcash', 'promo' => 'NOPE'])
            ->assertSessionHasErrors('promo');

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_fixed_discount_never_exceeds_the_net_amount(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));

        $business = $this->onboard();
        $this->subscription($business, 'basic', now()->copy()->subDays(15), now()->copy()->addDays(15), 99.0);
        $this->promo([
            'code' => 'BIG500',
            'discount_type' => 'fixed',
            'discount_value' => 500,
        ]);

        $quote = app(SubscriptionService::class)->quote($business->fresh(), 'premium', 'BIG500');

        $this->assertSame(149.5, $quote['net']);
        $this->assertSame(149.5, $quote['discount']);
        $this->assertSame(0.0, $quote['due']);
    }
}

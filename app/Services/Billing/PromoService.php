<?php

namespace App\Services\Billing;

use App\Models\Business;
use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use Illuminate\Support\Facades\DB;

/**
 * Promo lookup and redemption.
 *
 * A code is valid when it is active, inside its date window, under its
 * redemption cap, and has not been used by this business before. The discount
 * is always calculated server-side from the net amount (after unused-time
 * credit); the client only ever sends the code string.
 */
class PromoService
{
    /**
     * @return array{code: string, promo: ?PromoCode, error: ?string}
     */
    public function resolve(Business $business, ?string $code): array
    {
        $normalized = PromoCode::normalize($code);

        if ($normalized === '') {
            return ['code' => '', 'promo' => null, 'error' => null];
        }

        $promo = PromoCode::query()->where('code', $normalized)->first();

        if (! $promo) {
            return ['code' => $normalized, 'promo' => null, 'error' => __('That promo code is not valid.')];
        }

        if (! $promo->is_active) {
            return ['code' => $normalized, 'promo' => null, 'error' => __('That promo code is no longer active.')];
        }

        if ($promo->ends_at && $promo->ends_at->isPast()) {
            return ['code' => $normalized, 'promo' => null, 'error' => __('That promo code has expired.')];
        }

        if ($promo->max_redemptions !== null && $promo->redemptions_count >= $promo->max_redemptions) {
            return ['code' => $normalized, 'promo' => null, 'error' => __('That promo code has reached its limit.')];
        }

        if ($promo->redemptions()->where('business_id', $business->id)->exists()) {
            return ['code' => $normalized, 'promo' => null, 'error' => __('Your shop has already used that promo code.')];
        }

        return ['code' => $normalized, 'promo' => $promo, 'error' => null];
    }

    /** Front-end-safe snapshot of a resolved promo. */
    public function props(?PromoCode $promo, float $discount = 0.0): ?array
    {
        if (! $promo) {
            return null;
        }

        return [
            'id' => $promo->id,
            'code' => $promo->code,
            'label' => $promo->description ?: $promo->code,
            'type' => $promo->discount_type,
            'value' => (float) $promo->discount_value,
            'trial_days' => (int) $promo->trial_days,
            'discount' => round($discount, 2),
        ];
    }

    /**
     * Record the redemption exactly once. Called after a payment is marked
     * paid; repeating it is a no-op.
     */
    public function redeem(Business $business, Payment $payment): void
    {
        if (! $payment->promo_code_id) {
            return;
        }

        DB::transaction(function () use ($business, $payment) {
            $promo = PromoCode::query()->whereKey($payment->promo_code_id)->lockForUpdate()->first();

            if (! $promo) {
                return;
            }

            $redemption = PromoRedemption::query()->firstOrCreate(
                ['promo_code_id' => $promo->id, 'business_id' => $business->id],
                [
                    'payment_id' => $payment->id,
                    'discount' => (float) $payment->discount,
                    'trial_days' => (int) $payment->trial_days,
                ],
            );

            if ($redemption->wasRecentlyCreated) {
                $promo->increment('redemptions_count');
            }
        });
    }
}

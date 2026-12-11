<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Checkout attempt and receipt.
 *
 * Amounts are frozen at checkout time: `price` is the full new period,
 * `credit` is the prorated unused value of the old plan, `amount` is what the
 * gateway charged. A paid row is never re-charged (idempotency key is unique).
 */
class Payment extends Model
{
    protected $fillable = [
        'business_id', 'subscription_id', 'promo_code_id', 'reference', 'gateway', 'gateway_ref',
        'idempotency_key', 'plan', 'method', 'currency',
        'price', 'credit', 'discount', 'trial_days', 'amount', 'status', 'meta', 'paid_at',
    ];

    protected $casts = [
        'price' => 'float',
        'credit' => 'float',
        'discount' => 'float',
        'trial_days' => 'integer',
        'amount' => 'float',
        'meta' => 'array',
        'paid_at' => 'datetime',
    ];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }

    public function promoCode()
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }
}

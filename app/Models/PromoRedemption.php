<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One business's use of a promo code. Unique per code + business. */
class PromoRedemption extends Model
{
    protected $fillable = [
        'promo_code_id', 'business_id', 'payment_id', 'discount', 'trial_days',
    ];

    protected $casts = [
        'discount' => 'float',
        'trial_days' => 'integer',
    ];

    public function promoCode()
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** A checkout promo: discount, bonus days, or both. Managed by developers. */
class PromoCode extends Model
{
    protected $fillable = [
        'code', 'description', 'discount_type', 'discount_value',
        'trial_days', 'max_redemptions', 'redemptions_count',
        'ends_at', 'is_active',
    ];

    protected $casts = [
        'discount_value' => 'float',
        'trial_days' => 'integer',
        'max_redemptions' => 'integer',
        'redemptions_count' => 'integer',
        'ends_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public static function normalize(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    public function setCodeAttribute($value): void
    {
        $this->attributes['code'] = self::normalize($value);
    }

    public function redemptions()
    {
        return $this->hasMany(PromoRedemption::class);
    }

    public function isRedeemable(?Carbon $now = null): bool
    {
        $now = $now ?: now();

        if (! $this->is_active) {
            return false;
        }

        if ($this->ends_at && $this->ends_at->isPast()) {
            return false;
        }

        return $this->max_redemptions === null
            || $this->redemptions_count < $this->max_redemptions;
    }

    /** Discount on the amount still due after any unused-time credit. */
    public function discountFor(float $net): float
    {
        if ($net <= 0 || $this->discount_value <= 0) {
            return 0.0;
        }

        $discount = $this->discount_type === 'fixed'
            ? (float) $this->discount_value
            : $net * ((float) $this->discount_value / 100);

        return round(min($net, max(0, $discount)), 2);
    }
}

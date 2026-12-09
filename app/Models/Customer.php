<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Owner's private credit rating lives in `tag`: trusted | watch | none. */
class Customer extends Model
{
    protected $fillable = ['business_id', 'name', 'phone', 'tag', 'due_days'];

    protected $casts = ['due_days' => 'integer'];

    /** The payment window for this customer, or the shop default. */
    public function dueDays(int $fallback = 7): int
    {
        return $this->due_days ?: $fallback;
    }
}

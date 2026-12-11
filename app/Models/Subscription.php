<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One paid period of a plan. Upgrades close the old row, never edit it. */
class Subscription extends Model
{
    protected $fillable = [
        'business_id', 'plan', 'price', 'status',
        'current_period_start', 'current_period_end',
        'ended_at', 'scheduled_plan',
    ];

    protected $casts = [
        'price' => 'float',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->current_period_end->isFuture();
    }
}

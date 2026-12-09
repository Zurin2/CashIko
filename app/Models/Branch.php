<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    protected $fillable = [
        'business_id', 'name', 'location',
        'house_number', 'street', 'barangay', 'city', 'is_active',
    ];

    protected $casts = ['is_active' => 'boolean'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    /** Staff accounts pinned to this branch (one per branch in the demo). */
    public function staff()
    {
        return $this->hasMany(User::class);
    }
}

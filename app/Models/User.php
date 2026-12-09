<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_superadmin',
        'role',
        'business_id',
        'branch_id',
        'staff_password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'staff_password',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_superadmin' => 'boolean',
        'staff_password' => 'encrypted',
    ];

    /**
     * Owners own their Business (hasOne by user_id). Staff belong to the
     * Business they work for (belongsTo by business_id) and own nothing.
     */
    public function business()
    {
        return $this->isStaff()
            ? $this->belongsTo(Business::class, 'business_id')
            : $this->hasOne(Business::class, 'user_id');
    }

    /** The single branch a staff account is pinned to. */
    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    public function isAdmin(): bool
    {
        return ! $this->isStaff();
    }

    /**
     * Staff read/write exactly one branch; an owner sees every branch of the
     * business. This is the branch list the layout and branch selector use.
     */
    public function branches()
    {
        if ($this->isStaff()) {
            return Branch::query()->whereKey($this->branch_id);
        }

        return $this->business ? $this->business->branches() : Branch::query()->whereRaw('1 = 0');
    }
}

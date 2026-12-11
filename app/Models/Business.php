<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * CashIko domain model: {@link Business} owns {@link Branch}es and scopes every tenant record.
 * All date fields stay ISO strings on the wire so the Inertia/Vue client keeps the
 * format helpers from the spec (todayISO, friendlyDate, daysFromNow, ...).
 */
class Business extends Model
{
    protected $fillable = [
        'user_id', 'name', 'type', 'location', 'plan', 'trial_ends_at',
        'default_due_days', 'default_reminder_tone',
        'low_stock_threshold', 'language',
    ];

    protected $casts = [
        'trial_ends_at' => 'date:Y-m-d',
        'default_due_days' => 'integer',
        'low_stock_threshold' => 'integer',
    ];

    public function owner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function branches()
    {
        return $this->hasMany(Branch::class)->orderBy('created_at');
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function customers()
    {
        return $this->hasMany(Customer::class)->orderBy('name');
    }

    public function utangEntries()
    {
        return $this->hasMany(UtangEntry::class);
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function expenseCategories()
    {
        return $this->hasMany(ExpenseCategory::class)->orderBy('name');
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function chatMessages()
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function paymentMethods()
    {
        return $this->hasMany(PaymentMethod::class)->orderBy('sort');
    }

    public function stockOptions()
    {
        return $this->hasMany(StockOption::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class)->latest('id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class)->latest('id');
    }

    public function promoRedemptions()
    {
        return $this->hasMany(PromoRedemption::class);
    }

    /** Ensure the default paid-methods exist (idempotent). Utang is a debt record, not a method. */
    /**
     * Guarantee the two methods every sale can fall back on. Anything else
     * (Maya, custom e-wallets) is the owner's choice and can be deleted for
     * good, so it is seeded once at onboarding and never re-created here.
     */
    public function ensurePaymentMethods(): void
    {
        $defaults = [
            ['code' => 'cash', 'label' => 'Cash', 'sort' => 1],
            ['code' => 'gcash', 'label' => 'GCash', 'sort' => 2],
        ];

        foreach ($defaults as $d) {
            $this->paymentMethods()->firstOrCreate(['code' => $d['code']], $d);
        }
    }
}

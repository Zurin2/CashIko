<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Owner-managed expense category. Expenses keep `category` as a plain string;
 * this table is the vocabulary the form offers. Defaults are seeded lazily, so
 * an existing shop opens with its old categories already on the list.
 */
class ExpenseCategory extends Model
{
    public const DEFAULTS = [
        'Restock/Supplies', 'Utilities', 'Rent', 'Salary/Helper',
        'Transport', 'Internet/Load', 'Other',
    ];

    protected $fillable = ['business_id', 'name'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    /** Seed presets + the categories already used, only when the list is empty. */
    public static function ensureDefaults(Business $business): void
    {
        if ($business->expenseCategories()->exists()) {
            return;
        }

        $inUse = $business->expenses()->distinct()->pluck('category')->filter()->all();
        $names = array_values(array_unique(array_merge($inUse, self::DEFAULTS)));

        foreach ($names as $name) {
            $business->expenseCategories()->firstOrCreate(['name' => trim($name)]);
        }
    }

    /** Remember a category typed inline on the expense form. */
    public static function remember(Business $business, ?string $name): void
    {
        $name = trim((string) $name);

        if ($name === '') {
            return;
        }

        $business->expenseCategories()->firstOrCreate(['name' => $name]);
    }
}

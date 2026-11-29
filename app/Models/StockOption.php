<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One owner-managed term: a category or a unit (§8.6).
 *
 * Seeded lazily from the presets + whatever the business already has, so an
 * existing shop never opens an empty list and a deleted term is not resurrected
 * (seeding only runs while a type is completely empty).
 */
class StockOption extends Model
{
    public const CATEGORY = 'category';

    public const UNIT = 'unit';

    public const DEFAULT_CATEGORIES = [
        'Drinks', 'Snacks', 'Noodles', 'Pantry', 'Bakery',
        'Toiletries', 'Vice', 'Service', 'Other',
    ];

    public const DEFAULT_UNITS = [
        'pcs', 'pack', 'bottle', 'kg', 'sachet', 'stick', 'box', 'loaf', 'kilo',
    ];

    protected $fillable = ['business_id', 'type', 'name'];

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    /** The product column this term writes to. */
    public function column(): string
    {
        return $this->type === self::CATEGORY ? 'category' : 'unit';
    }

    /** Seed presets + the terms already in use, only when a type is empty. */
    public static function ensureDefaults(Business $business): void
    {
        foreach ([self::CATEGORY, self::UNIT] as $type) {
            if ($business->stockOptions()->where('type', $type)->exists()) {
                continue;
            }

            $inUse = $type === self::CATEGORY
                ? $business->products()->whereNotNull('category')->distinct()->pluck('category')->all()
                : $business->products()->distinct()->pluck('unit')->filter()->all();

            $names = array_values(array_unique(array_merge(
                $inUse,
                $type === self::CATEGORY ? self::DEFAULT_CATEGORIES : self::DEFAULT_UNITS,
            )));

            foreach ($names as $name) {
                $business->stockOptions()->firstOrCreate(['type' => $type, 'name' => trim($name)]);
            }
        }
    }

    /** Remember a term the owner typed inline on the product form. */
    public static function remember(Business $business, string $type, ?string $name): void
    {
        $name = trim((string) $name);

        if ($name === '') {
            return;
        }

        $business->stockOptions()->firstOrCreate(['type' => $type, 'name' => $name]);
    }
}

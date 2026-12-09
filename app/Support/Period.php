<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;

/** Date-range and branch-scoping helpers shared by every controller (spéc §7). */
class Period
{
    public static function today(): Carbon
    {
        return now()->startOfDay();
    }

    /** Monday-based week start, matching the spec's startOfWeekISO. */
    public static function week(): Carbon
    {
        return now()->startOfWeek();
    }

    public static function month(): Carbon
    {
        return now()->startOfMonth();
    }

    /** Resolve a range chip: today | week | month | all → start Carbon or null. */
    public static function resolve(?string $range): ?Carbon
    {
        return match ($range) {
            'today' => self::today(),
            'week' => self::week(),
            'month' => self::month(),
            default => null,
        };
    }

    public static function daysBack(int $n): Carbon
    {
        return now()->subDays($n - 1)->startOfDay();
    }

    /** Local YYYY-MM-DD key used to group daily summaries. */
    public static function dayKey(CarbonImmutable|Carbon|string $date): string
    {
        return Carbon::parse($date)->timezone(config('app.timezone'))->format('Y-m-d');
    }

    /**
     * Branch scoping (§7.12): ?branch=all|<id>. Invalid or inactive ids fall
     * back to "all" — a deactivated branch is out of the dropdowns, so it must
     * not keep scoping the numbers either.
     * Returns [branchId|null(all), appliedId|null for writes fallback].
     */
    public static function branch($business, ?string $param): array
    {
        // Staff are pinned to one branch. Ignore ?branch entirely so a crafted
        // query string cannot pull another branch's numbers.
        $user = auth()->user();
        if ($user && method_exists($user, 'isStaff') && $user->isStaff()) {
            $pinned = $user->branch_id;

            return [$pinned, $pinned];
        }

        $selected = null; // null = all branches

        if ($param && $param !== 'all') {
            $branch = $business->branches()->where('is_active', true)->find($param);
            $selected = $branch?->id;
        }

        $fallback = $business->branches()->where('is_active', true)->orderBy('created_at')->first()?->id
            ?? $business->branches()->orderBy('created_at')->first()?->id;

        return [$selected, $fallback];
    }
}

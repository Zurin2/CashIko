<?php

namespace App\Http\Controllers;

use App\Models\StockOption;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Owner-managed category and unit lists for the Stock page (§8.6). */
class StockOptionController extends Controller
{
    public function store(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'type' => 'required|in:category,unit',
            'name' => 'required|string|max:60',
        ]);

        $name = trim($data['name']);

        if ($this->taken($business, $data['type'], $name)) {
            return back()->with('error', __(':name is already on the list.', ['name' => $name]));
        }

        $business->stockOptions()->create(['type' => $data['type'], 'name' => $name]);

        return back()->with('success', __(':name added.', ['name' => $name]));
    }

    /** Rename a term and rewrite every product that used the old spelling. */
    public function update(Request $request, StockOption $option)
    {
        $business = $request->user()->business;
        abort_unless($option->business_id === $business->id, 403);

        $data = $request->validate(['name' => 'required|string|max:60']);
        $name = trim($data['name']);
        $old = $option->name;

        if ($name === $old) {
            return back();
        }

        if ($this->taken($business, $option->type, $name, $option->id)) {
            return back()->with('error', __(':name is already on the list.', ['name' => $name]));
        }

        DB::transaction(function () use ($business, $option, $old, $name) {
            $option->update(['name' => $name]);
            $business->products()->where($option->column(), $old)->update([$option->column() => $name]);
        });

        return back()->with('success', __('Renamed to :name.', ['name' => $name]));
    }

    /** Refuse while products still point at the term — silence beats orphans. */
    public function destroy(Request $request, StockOption $option)
    {
        $business = $request->user()->business;
        abort_unless($option->business_id === $business->id, 403);

        if ($business->products()->where($option->column(), $option->name)->exists()) {
            return back()->with('error', __(':name is still used by a product. Rename it instead.', ['name' => $option->name]));
        }

        $option->delete();

        return back()->with('success', __(':name removed.', ['name' => $option->name]));
    }

    private function taken($business, string $type, string $name, ?int $exceptId = null): bool
    {
        return $business->stockOptions()
            ->where('type', $type)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->exists();
    }
}

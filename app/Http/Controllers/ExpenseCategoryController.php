<?php

namespace App\Http\Controllers;

use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Owner-managed expense categories (Gastos) − the same pattern as stock terms. */
class ExpenseCategoryController extends Controller
{
    public function store(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate(['name' => 'required|string|max:60']);
        $name = trim($data['name']);

        if ($this->taken($business, $name)) {
            return back()->with('error', __(':name is already on the list.', ['name' => $name]));
        }

        $business->expenseCategories()->create(['name' => $name]);

        return back()->with('success', __(':name added.', ['name' => $name]));
    }

    /** Rename a category and rewrite every expense that used the old spelling. */
    public function update(Request $request, ExpenseCategory $category)
    {
        $business = $request->user()->business;
        abort_unless($category->business_id === $business->id, 403);

        $data = $request->validate(['name' => 'required|string|max:60']);
        $name = trim($data['name']);
        $old = $category->name;

        if ($name === $old) {
            return back();
        }

        if ($this->taken($business, $name, $category->id)) {
            return back()->with('error', __(':name is already on the list.', ['name' => $name]));
        }

        DB::transaction(function () use ($business, $category, $old, $name) {
            $category->update(['name' => $name]);
            $business->expenses()->where('category', $old)->update(['category' => $name]);
        });

        return back()->with('success', __('Renamed to :name.', ['name' => $name]));
    }

    /** Refuse while expenses still point at the category. */
    public function destroy(Request $request, ExpenseCategory $category)
    {
        $business = $request->user()->business;
        abort_unless($category->business_id === $business->id, 403);

        if ($business->expenses()->where('category', $category->name)->exists()) {
            return back()->with('error', __(':name is still used by an expense. Rename it instead.', ['name' => $category->name]));
        }

        $category->delete();

        return back()->with('success', __(':name removed.', ['name' => $category->name]));
    }

    private function taken($business, string $name, ?int $exceptId = null): bool
    {
        return $business->expenseCategories()
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->exists();
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Support\Period;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Gastos (§8.8): chips + list + add sheet, month scope by default. */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $business = $request->user()->business;
        ExpenseCategory::ensureDefaults($business);

        [$branchId, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));

        $start = Period::resolve($request->query('range', 'month')) ?: Period::month();
        $category = $request->query('category', 'all');

        $expenses = $business->expenses()
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->where('date', '>=', $start->toDateString())
            ->when($category !== 'all', fn ($q) => $q->where('category', $category))
            ->orderByDesc('date')->orderByDesc('id')
            ->limit(500)
            ->get();

        // Usage counts are business-wide: a category used in another branch is
        // still in use, so the manage sheet must not offer to delete it.
        $use = $business->expenses()->distinct()->pluck('category')->countBy()->all();

        return Inertia::render('Expenses/Index', [
            'expenses' => $expenses->map(fn ($e) => [
                'id' => $e->id,
                'amount' => $e->amount,
                'category' => $e->category,
                'custom_category' => $e->custom_category,
                'date' => $e->date,
                'note' => $e->note,
                'branch_id' => $e->branch_id,
            ]),
            'total' => $expenses->sum('amount'),
            'categories' => $business->expenseCategories()->pluck('name')->values(),
            'categoryList' => $business->expenseCategories()->get()->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'used' => (int) ($use[$c->name] ?? 0),
            ])->values(),
            'filters' => ['range' => $request->query('range', 'month'), 'category' => $category],
        ]);
    }

    public function store(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.5',
            'category' => 'required|string|max:60',
            'custom_category' => 'nullable|string|max:60',
            'date' => 'required|date',
            'note' => 'nullable|string|max:500',
        ]);

        // "Other" plus a typed name becomes a real category, so it appears in
        // the list and the chips from then on.
        $data['category'] = trim(
            $data['category'] === 'Other' && trim((string) ($data['custom_category'] ?? '')) !== ''
                ? $data['custom_category']
                : $data['category']
        );
        $data['custom_category'] = null;
        ExpenseCategory::remember($business, $data['category']);

        [$all, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));

        $business->expenses()->create($data + ['branch_id' => $all ?: $fallback]);

        return redirect()->to('/expenses')->with('success', __('Expense logged: ₱:amount', ['amount' => number_format($data['amount'], 2)]));
    }

    public function destroy(Request $request, $expenseId)
    {
        $expense = $request->user()->business->expenses()->findOrFail($expenseId);
        $expense->delete();

        return redirect()->to('/expenses')->with('error', __('Expense deleted.'));
    }
}

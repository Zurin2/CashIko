<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\StockMovement;
use App\Models\StockOption;
use App\Support\Period;
use App\Support\Photo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** Stock page (§8.6) + product CRUD + restock flow (§7.6). */
class ProductController extends Controller
{
    public function index(Request $request)
    {
        $business = $request->user()->business;
        StockOption::ensureDefaults($business);

        [$branchId, $fallback] = Period::branch($business, $request->query('branch'));

        $search = $request->query('search');
        $status = $request->query('status', 'all');
        $category = $request->query('category', 'all');

        $products = $business->products()
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->when($search, fn ($q) => $q->where('name', 'like', "%{$search}%"))
            ->when($category !== 'all', fn ($q) => $q->where('category', $category))
            ->orderBy('name')
            ->get();

        $products = $products->filter(function ($p) use ($status) {
            $state = match (true) {
                $p->quantity <= 0 => 'out',
                $p->quantity <= $p->low_stock_threshold => 'low',
                default => 'okay',
            };

            return match ($status) {
                'low' => $state === 'low',
                'out' => $state === 'out',
                'dead' => $this->isDeadStock($p),
                default => true,
            };
        })->values();

        $branches = $business->branches()->get();

        /* Usage counts come from every product of the business, not just the
           filtered view — a term in use in another branch is still in use. */
        $usage = $business->products()->get(['category', 'unit']);
        $categoryUse = $usage->whereNotNull('category')->countBy('category');
        $unitUse = $usage->countBy('unit');

        return Inertia::render('Stock/Index', [
            'products' => $products->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'category' => $p->category,
                'unit' => $p->unit,
                'quantity' => $p->quantity,
                'cost_price' => $p->cost_price,
                'selling_price' => $p->selling_price,
                'low_stock_threshold' => $p->low_stock_threshold,
                'expiration_date' => $p->expiration_date?->toDateString(),
                'photo_url' => Photo::signedUrl($p->photo_path),
                'branch_id' => $p->branch_id,
                'branch_name' => $branches->find($p->branch_id)?->name,
                'status' => match (true) {
                    $p->quantity <= 0 => 'out',
                    $p->quantity <= $p->low_stock_threshold => 'low',
                    default => 'okay',
                },
                'is_dead_stock' => $this->isDeadStock($p),
            ]),
            'categories' => $this->terms($business, StockOption::CATEGORY, $categoryUse),
            'units' => $this->terms($business, StockOption::UNIT, $unitUse),
            'filters' => [
                'search' => (string) $search,
                'status' => $status,
                'category' => $category,
            ],
        ]);
    }

    /** Terms of one type, with how many products still use each. */
    private function terms($business, string $type, $use)
    {
        return $business->stockOptions()
            ->where('type', $type)
            ->orderBy('name')
            ->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'type' => $o->type,
                'name' => $o->name,
                'used' => (int) ($use[$o->name] ?? 0),
            ])
            ->values();
    }

    /**
     * Dead stock = still on the shelf, and 30 days have passed with no sale.
     * The clock starts at the last sale, or at creation when it never sold —
     * a product added this morning is not dead yet.
     */
    private function isDeadStock($p): bool
    {
        if ($p->quantity <= 0) {
            return false;
        }

        $anchor = $p->last_sold_at ?? $p->created_at;

        return $anchor !== null && $anchor->lt(now()->subDays(30));
    }

    public function store(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'name' => 'required|string|max:160',
            'category' => 'nullable|string|max:60',
            'unit' => 'required|string|max:20',
            'quantity' => 'required|numeric|min:0',
            'cost_price' => 'required|numeric|min:0',
            'selling_price' => 'required|numeric|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'branch_id' => 'nullable|integer',
            'photo_path' => 'nullable|string|max:255',
            'expiration_date' => 'nullable|date',
        ]);

        [$all, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));
        $data['branch_id'] = collect([$data['branch_id'] ?? null, $all, $fallback])->first(fn ($id) => $business->branches()->where('id', $id)->exists()
        );
        $data['low_stock_threshold'] = $data['low_stock_threshold'] ?? $business->low_stock_threshold;

        StockOption::remember($business, StockOption::CATEGORY, $data['category'] ?? null);
        StockOption::remember($business, StockOption::UNIT, $data['unit']);

        $product = $business->products()->create($data);

        if ($product->quantity > 0) {
            StockMovement::create([
                'business_id' => $business->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'branch_id' => $product->branch_id,
                'type' => 'restock',
                'quantity_change' => $product->quantity,
                'cost_price' => $product->cost_price,
                'date' => now()->toDateString(),
            ]);
        }

        return redirect()->to('/stock')->with('success', __(':name added to stock.', ['name' => $product->name]));
    }

    public function update(Request $request, $productId)
    {
        $business = $request->user()->business;
        $product = $business->products()->findOrFail($productId);

        $data = $request->validate([
            'name' => 'required|string|max:160',
            'category' => 'nullable|string|max:60',
            'unit' => 'required|string|max:20',
            'cost_price' => 'required|numeric|min:0',
            'selling_price' => 'required|numeric|min:0',
            'low_stock_threshold' => 'nullable|integer|min:0',
            'branch_id' => 'nullable|integer',
            'photo_path' => 'nullable|string|max:255',
            'expiration_date' => 'nullable|date',
        ]);

        // Only branches of this business may be assigned (same guard as store).
        $data['branch_id'] = collect([$data['branch_id'] ?? null, $product->branch_id])->first(
            fn ($id) => $id !== null && $business->branches()->where('id', $id)->exists()
        );

        StockOption::remember($business, StockOption::CATEGORY, $data['category'] ?? null);
        StockOption::remember($business, StockOption::UNIT, $data['unit']);

        $product->update($data);

        return redirect()->to('/stock')->with('success', __('Product updated.'));
    }

    public function destroy(Request $request, $productId)
    {
        $product = $request->user()->business->products()->findOrFail($productId);
        $product->delete();

        return redirect()->to('/stock')->with('success', __(':name deleted.', ['name' => $product->name]));
    }

    /** Section 7.6: stock up + new cost + restock movement + Restock/Supplies expense. */
    public function restock(Request $request, $productId)
    {
        $business = $request->user()->business;
        $product = $business->products()->findOrFail($productId);

        $data = $request->validate([
            'quantity' => 'required|numeric|min:1',
            'cost_price' => 'required|numeric|min:0',
            'supplier' => 'nullable|string|max:120',
        ]);

        [$all, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));
        $branchId = $product->branch_id ?: $fallback;

        // Stock increment, movement, and expense must land together or not at all.
        DB::transaction(function () use ($business, $product, $data, $branchId) {
            $product->increment('quantity', $data['quantity']);
            $product->update(['cost_price' => $data['cost_price']]);

            StockMovement::create([
                'business_id' => $business->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'branch_id' => $branchId,
                'type' => 'restock',
                'quantity_change' => $data['quantity'],
                'cost_price' => $data['cost_price'],
                'supplier' => $data['supplier'] ?? null,
                'date' => now()->toDateString(),
            ]);

            Expense::create([
                'business_id' => $business->id,
                'branch_id' => $branchId,
                'amount' => round($data['quantity'] * $data['cost_price'], 2),
                'category' => 'Restock/Supplies',
                'date' => now()->toDateString(),
                'note' => "Restock {$product->name}".(isset($data['supplier']) ? " · {$data['supplier']}" : ''),
            ]);
        });

        return redirect()->to('/stock')->with('success', __(':name restocked — expense logged too.', ['name' => $product->name]));
    }

    /**
     * Bulk restock: one sheet, many products. Each line with a quantity gets its
     * own stock movement and expense, so the P&L stays per-product exactly like
     * a single restock. Lines left at 0 are skipped.
     */
    public function bulkRestock(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'supplier' => 'nullable|string|max:120',
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|numeric|min:0',
            'items.*.cost_price' => 'nullable|numeric|min:0',
        ]);

        $lines = collect($data['items'])
            ->filter(fn ($line) => (float) $line['quantity'] > 0)
            ->keyBy('id');

        if ($lines->isEmpty()) {
            return back()->with('error', __('Enter a quantity for at least one product.'));
        }

        [, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));
        $supplier = $data['supplier'] ?? null;
        $count = 0;
        $total = 0.0;

        DB::transaction(function () use ($business, $lines, $fallback, $supplier, &$count, &$total) {
            foreach ($business->products()->whereIn('id', $lines->keys())->get() as $product) {
                $line = $lines[$product->id];
                $quantity = (float) $line['quantity'];
                $cost = isset($line['cost_price']) && $line['cost_price'] !== ''
                    ? (float) $line['cost_price']
                    : (float) $product->cost_price;
                $branchId = $product->branch_id ?: $fallback;

                $product->increment('quantity', $quantity);
                $product->update(['cost_price' => $cost]);

                StockMovement::create([
                    'business_id' => $business->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'branch_id' => $branchId,
                    'type' => 'restock',
                    'quantity_change' => $quantity,
                    'cost_price' => $cost,
                    'supplier' => $supplier,
                    'date' => now()->toDateString(),
                ]);

                Expense::create([
                    'business_id' => $business->id,
                    'branch_id' => $branchId,
                    'amount' => round($quantity * $cost, 2),
                    'category' => 'Restock/Supplies',
                    'date' => now()->toDateString(),
                    'note' => "Restock {$product->name}".($supplier ? " · {$supplier}" : ''),
                ]);

                $count++;
                $total += round($quantity * $cost, 2);
            }
        });

        return redirect()->to('/stock')->with('success', __(':count products restocked — ₱:total logged as expense.', [
            'count' => $count,
            'total' => number_format($total, 2),
        ]));
    }

    /** Private photo upload → path; the product stores photo_path. */
    public function uploadPhoto(Request $request)
    {
        $request->validate(['photo' => 'required|image|max:5120']);

        $path = $request->file('photo')->store('products', 'private');

        return response()->json(['photo_path' => $path]);
    }
}

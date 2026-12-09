<?php

namespace App\Http\Controllers;

use App\Models\UtangEntry;
use App\Support\Period;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Utang ledger (Â§8.7) with Â§7.4 balances/statuses and Â§7.9 payment routing. */
class UtangController extends Controller
{
    public function index(Request $request)
    {
        $business = $request->user()->business;
        [$branchId, $fallback] = Period::branch($business, $request->query('branch'));

        // Spec keeps UtangEntry all-time reads business-wide on some screens;
        // Utang page itself is branch-scoped when a branch is selected.
        $entries = $business->utangEntries()
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->orderByDesc('date')->orderByDesc('id')
            ->get();

        $customers = $business->customers()->orderBy('name')->get()
            ->filter(fn ($c) => $branchId ? $entries->contains('customer_id', $c->id) : true);

        $branches = $business->branches()->get();
        $today = now()->toDateString();

        $rows = $customers->map(function ($c) use ($entries, $today) {
            $mine = $entries->where('customer_id', $c->id);
            $utangSum = $mine->where('type', 'utang')->sum('amount');
            $paidSum = $mine->where('type', 'payment')->sum('amount');
            $balance = round($utangSum - $paidSum, 2);
            $oldestDue = $mine->where('type', 'utang')
                ->filter(fn ($e) => $e->due_date !== null)
                ->map(fn ($e) => $e->due_date->format('Y-m-d'))
                ->min();

            $status = match (true) {
                $balance <= 0 => ['label' => 'Up to date', 'color' => 'green'],
                $oldestDue !== null && $oldestDue < $today => ['label' => 'Overdue', 'color' => 'red'],
                $oldestDue !== null && $oldestDue <= now()->addDays(3)->toDateString() => ['label' => 'Due soon', 'color' => 'orange'],
                $balance > 0 => ['label' => 'Outstanding', 'color' => 'blue'],
                default => ['label' => 'Up to date', 'color' => 'green'],
            };

            return [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'tag' => $c->tag,
                'due_days' => $c->due_days,
                'balance' => $balance,
                'utang_sum' => $utangSum,
                'paid_sum' => $paidSum,
                'oldest_due' => $oldestDue,
                'status' => $status,
            ];
        });

        $totals = [
            'outstanding' => round($rows->sum('balance'), 2),
            'collected_this_month' => round($entries
                ->where('type', 'payment')
                ->filter(fn ($e) => $e->date->isCurrentMonth())
                ->sum('amount'), 2),
        ];

        return Inertia::render('Utang/Index', [
            'customers' => $rows->values(),
            'defaultDueDays' => $business->default_due_days,
            'entries' => $entries->map(fn ($e) => [
                'id' => $e->id,
                'customer_id' => $e->customer_id,
                'customer_name' => $e->customer_name,
                'type' => $e->type,
                'amount' => (float) $e->amount,
                'date' => $e->date->toDateString(),
                'due_date' => $e->due_date?->toDateString(),
                'note' => $e->note,
                'branch_id' => $e->branch_id,
                'branch_name' => $branches->find($e->branch_id)?->name,
                'from_sale' => $e->sale_id !== null,
            ]),
            'totals' => $totals,
            'branches' => $branches,
        ]);
    }

    /** Â§7.9: standalone utang record; the POS also writes here via sale_id link (Â§7.7). */
    public function storeUtang(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'customer_id' => 'nullable|integer',
            'new_customer.name' => 'nullable|string|max:120',
            'new_customer.phone' => 'nullable|string|max:40',
            'new_customer.tag' => 'nullable|in:none,trusted,watch',
            'new_customer.due_days' => 'nullable|integer|min:1|max:365',
            'amount' => 'required|numeric|min:1',
            'due_date' => 'nullable|date|after_or_equal:today',
            'branch_id' => 'nullable|integer',
            'note' => 'nullable|string|max:500',
        ]);

        // A debt needs a customer - never invent a generic walk-in record.
        if (empty($data['customer_id']) && empty($data['new_customer']['name'] ?? null)) {
            return back()->with('error', __('A customer is required for utang.'));
        }

        // Branch must belong to this business (same guard as the POS).
        [$all, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));
        $branchId = collect([$data['branch_id'] ?? null, $all, $fallback])->first(
            fn ($id) => $business->branches()->where('id', $id)->exists()
        );

        $customerId = $data['customer_id'] ?? null;

        $customer = $customerId ? $business->customers()->find($customerId)
            : $business->customers()->create([
                'name' => $data['new_customer']['name'] ?? 'Walk-in customer',
                'phone' => $data['new_customer']['phone'] ?? null,
                'tag' => $data['new_customer']['tag'] ?? 'none',
                'due_days' => $data['new_customer']['due_days'] ?? null,
            ]);

        if (! $customer) {
            return back()->with('error', __('Customer not found.'));
        }

        // A customer's own window wins over the shop default for a new utang.
        $dueDays = (int) ($customer->due_days ?: ($data['new_customer']['due_days'] ?? $business->default_due_days));

        UtangEntry::create([
            'business_id' => $business->id,
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'type' => 'utang',
            'amount' => $data['amount'],
            'date' => now()->toDateString(),
            'due_date' => $data['due_date'] ?? now()->addDays($dueDays)->toDateString(),
            'note' => $data['note'] ?? null,
            'recorded_by_id' => $business->user_id,
        ]);

        return redirect()->to('/utang')->with('success', __('Utang recorded for :name: ₱:amount', ['name' => $customer->name, 'amount' => number_format($data['amount'], 2)]));
    }

    /** Payment attribution: viewing All Branches credits the branch owed the most (Â§7.9). */
    public function storePayment(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'customer_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.5',
            'date' => 'required|date|before_or_equal:today',
            'branch_id' => 'nullable|integer',
            'note' => 'nullable|string|max:500',
        ]);

        $customer = $business->customers()->findOrFail($data['customer_id']);

        [$selected, $fallback] = Period::branch($business, $request->input('branch', $request->query('branch')));

        // A payment cannot exceed the outstanding utang - that would flip the
        // ledger negative and show the customer as "Up to date" while owed money.
        // When one branch is selected, the balance is that branch's balance too.
        $scoped = $business->utangEntries()->where('customer_id', $customer->id)
            ->when($selected, fn ($q) => $q->whereBranchId($selected));
        $balance = round(
            (clone $scoped)->where('type', 'utang')->sum('amount')
            - (clone $scoped)->where('type', 'payment')->sum('amount'),
            2
        );

        if ($data['amount'] > $balance + 0.001) {
            return back()->with('error', __('Payment (:paid) is larger than the utang (:owed).', [
                'paid' => number_format($data['amount'], 2),
                'owed' => number_format(max($balance, 0), 2),
            ]));
        }

        $branchId = $selected
            ?: collect([$data['branch_id'] ?? null, $fallback])->first(
                fn ($id) => $business->branches()->where('id', $id)->exists()
            )
            ?: $this->branchOwedMost($business, $customer)
            ?: $fallback;

        UtangEntry::create([
            'business_id' => $business->id,
            'branch_id' => $branchId,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'type' => 'payment',
            'amount' => $data['amount'],
            'date' => $data['date'],
            'note' => $data['note'] ?? null,
            'recorded_by_id' => $business->user_id,
        ]);

        return redirect()->to('/utang')->with('success', __('Payment recorded. Thank you!'));
    }

    private function branchOwedMost($business, $customer): ?int
    {
        $rows = $business->utangEntries()
            ->where('customer_id', $customer->id)
            ->selectRaw('branch_id, SUM(CASE WHEN type = ? THEN amount ELSE 0 END) - SUM(CASE WHEN type = ? THEN amount ELSE 0 END) as owed', ['utang', 'payment'])
            ->groupBy('branch_id')->orderByDesc('owed')->get();

        return $rows->first()?->branch_id;
    }

    public function setTag(Request $request, $customerId)
    {
        $data = $request->validate(['tag' => 'required|in:none,trusted,watch']);

        $customer = $request->user()->business->customers()->findOrFail($customerId);
        $customer->update(['tag' => $data['tag']]);

        return back()->with('success', __('Saved: :name → :tag.', ['name' => $customer->name, 'tag' => $data['tag']]));
    }

    /** Per-customer payment window for new utang (null = shop default). */
    public function setDueDays(Request $request, $customerId)
    {
        $data = $request->validate(['due_days' => 'nullable|integer|min:1|max:365']);

        $customer = $request->user()->business->customers()->findOrFail($customerId);
        $customer->update(['due_days' => $data['due_days'] ?? null]);

        return back()->with('success', $customer->due_days
            ? __(':name pays within :days days.', ['name' => $customer->name, 'days' => $customer->due_days])
            : __(':name follows the shop default of :days days.', ['name' => $customer->name, 'days' => $request->user()->business->default_due_days]));
    }

    /** Void one ledger row. A POS-linked row must be voided through its sale. */
    public function voidEntry(Request $request, $entryId)
    {
        $business = $request->user()->business;
        $entry = $business->utangEntries()->find($entryId);

        if (! $entry) {
            return back()->with('error', __('That entry is already gone.'));
        }

        if ($entry->sale_id) {
            return back()->with('error', __('This utang came from a sale. Void the sale instead so the stock returns too.'));
        }

        $entry->delete();

        return back()->with('success', $entry->type === 'payment'
            ? __('Payment voided. The balance is back to what it was.')
            : __('Utang voided.'));
    }
}

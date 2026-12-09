<?php

namespace App\Http\Controllers;

use App\Services\SalesAnalyticsService;
use App\Support\Payment;
use App\Support\Period;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reports (§8.9) + CSV export. Range chips: today / week / month. */
class ReportsController extends Controller
{
    private function window(Request $request): array
    {
        $business = $request->user()->business;
        [$branchId, $fallback] = Period::branch($business, $request->query('branch'));
        $range = $request->query('range', 'week');
        $start = Period::resolve($range) ?: Period::week();

        $sales = $business->sales()->active()
            ->where('date_time', '>=', $start)
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->orderBy('date_time')
            ->get();

        $expenses = $business->expenses()
            ->where('date', '>=', $start->toDateString())
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->get();

        $utangEntries = $business->utangEntries()
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->get();

        return [$business, $branchId, $range, $start, $sales, $expenses, $utangEntries];
    }

    public function index(Request $request)
    {
        $data = $this->payload($request);

        return Inertia::render('Reports/Index', [
            'range' => $data['range'],
            'profit' => $data['profit'],
            'trend' => $data['trend'],
            'topProducts' => $data['topProducts'],
            'payments' => $data['payments'],
            'expensesByCategory' => $data['expensesByCategory'],
            'utang' => $data['utang'],
            'deadStock' => $data['deadStock'],
        ]);
    }

    /** A4 report sheet — a real document, not a screenshot of the app page. */
    public function print(Request $request)
    {
        $data = $this->payload($request);

        return view('reports.print', $data);
    }

    /** One source of truth for the on-screen report and the printed one. */
    private function payload(Request $request): array
    {
        [$business, $branchId, $range, $start, $sales, $expenses, $utangEntries] = $this->window($request);

        $profit = SalesAnalyticsService::profit($sales);

        // Same dead-stock rule as the Stock page: anchor on last sale, or on the
        // day the product was added when it never sold.
        $deadStock = $business->products()
            ->when($branchId, fn ($q) => $q->whereBranchId($branchId))
            ->get()
            ->filter(function ($p) {
                if ($p->quantity <= 0) {
                    return false;
                }
                $anchor = $p->last_sold_at ?? $p->created_at;

                return $anchor !== null && $anchor->lt(now()->subDays(30));
            })
            ->values();

        return [
            'business' => $business,
            'range' => $range,
            'start' => $start,
            'rangeLabel' => match ($range) {
                'today' => __('Today'),
                'month' => __('This month'),
                default => __('This week'),
            },
            'branchName' => $branchId ? $business->branches()->find($branchId)?->name : null,
            'profit' => [
                'sales' => $profit['total'],
                'cost' => $profit['cost'],
                'expenses' => round($expenses->sum('amount'), 2),
                'realProfit' => round($profit['profit'] - $expenses->sum('amount'), 2),
                'margin' => $profit['total'] > 0 ? round(($profit['profit'] - $expenses->sum('amount')) / $profit['total'] * 100, 1) : 0,
            ],
            'trend' => SalesAnalyticsService::series($sales, 7),
            'topProducts' => SalesAnalyticsService::topProducts($sales, 5),
            'payments' => SalesAnalyticsService::byPayment($sales),
            'expensesByCategory' => SalesAnalyticsService::expensesByCategory($expenses),
            'utang' => [
                'outstanding' => round(
                    $utangEntries->where('type', 'utang')->sum('amount')
                    - $utangEntries->where('type', 'payment')->sum('amount'), 2
                ),
                'inWindow' => round($utangEntries->where('type', 'payment')->filter(
                    fn ($e) => $e->date->gt($start)
                )->sum('amount'), 2),
            ],
            'deadStock' => $deadStock->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'category' => $p->category,
                'quantity' => $p->quantity,
                'unit' => $p->unit,
                'value' => round($p->quantity * $p->cost_price, 2),
            ])->all(),
            'txnCount' => $sales->count(),
            'generatedAt' => now(),
        ];
    }

    /** cashiko-sales.csv: Date, Items, Payment, Total, Cost — active window only. */
    public function csv(Request $request): StreamedResponse
    {
        [, , , , $sales] = $this->window($request);

        $filename = 'cashiko-sales-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($sales) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Items', 'Payment', 'Total', 'Cost']);
            foreach ($sales as $sale) {
                fputcsv($out, [
                    $sale->date_time->format('Y-m-d H:i'),
                    collect($sale->items)->map(fn ($i) => sprintf('%g× %s', $i['quantity'], $i['name']))->implode('; '),
                    Payment::label($sale->payment_type),
                    number_format($sale->total, 2),
                    number_format($sale->total_cost, 2),
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}

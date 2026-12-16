<?php

namespace App\Services;

use App\Models\Business;
use App\Support\Period;
use Illuminate\Support\Facades\Http;

/**
 * "Tanong kay CashIko" (§11.1).
 *
 * Two layers:
 *   1. A deterministic, data-grounded answer engine. It understands the
 *      business vocabulary (English + Filipino/Taglish), detects the intent
 *      and the time window, and answers from the snapshot with real numbers.
 *      This runs first so questions like "who has the biggest and lowest
 *      utang?" are always exact, even without an API key.
 *   2. Optional Gemini / OpenAI-compatible fallback for open-ended questions
 *      the engine cannot classify.
 *
 * There are no canned tips: an answer only says what the data supports.
 */
class AssistantService
{
    public function buildContext(Business $business, ?int $branchId = null): array
    {
        $branchName = $branchId ? $business->branches()->find($branchId)?->name : null;
        $sales = fn () => $business->sales()->active()->when($branchId, fn ($q) => $q->whereBranchId($branchId));
        $expenses = fn () => $business->expenses()->when($branchId, fn ($q) => $q->whereBranchId($branchId));
        $entries = fn () => $business->utangEntries()->when($branchId, fn ($q) => $q->whereBranchId($branchId));
        $products = $business->products()->when($branchId, fn ($q) => $q->whereBranchId($branchId))->get();

        $todaySales = $sales()->where('date_time', '>=', Period::today())->get();
        $yesterdaySales = $sales()
            ->where('date_time', '>=', Period::today()->subDay())
            ->where('date_time', '<', Period::today())
            ->get();
        $weekSales = $sales()->where('date_time', '>=', Period::week())->get();
        $monthSales = $sales()->where('date_time', '>=', Period::month())->get();
        $allSales = $sales()->get();

        $todayExpenses = $expenses()->where('date', '>=', Period::today()->toDateString())->get();
        $weekExpenses = $expenses()->where('date', '>=', Period::week()->toDateString())->get();
        $monthExpenses = $expenses()->where('date', '>=', Period::month()->toDateString())->get();

        $ledger = $entries()->get();
        $ledgerByCustomer = $ledger->groupBy(fn ($e) => $e->customer_id ?: $e->customer_name);

        $balances = $ledgerByCustomer->map(function ($group) {
            return [
                'name' => $group->first()->customer_name,
                'amount' => round($group->where('type', 'utang')->sum('amount') - $group->where('type', 'payment')->sum('amount'), 2),
            ];
        })->filter(fn ($row) => $row['amount'] > 0.009)->sortByDesc('amount')->values();

        $today = now()->toDateString();
        $dueSoonUntil = now()->addDays(3)->toDateString();

        $overdue = $ledgerByCustomer->map(function ($group) use ($today) {
            $due = $group->where('type', 'utang')->filter(fn ($e) => $e->due_date !== null)
                ->map(fn ($e) => $e->due_date->format('Y-m-d'))->min();
            $balance = round($group->where('type', 'utang')->sum('amount') - $group->where('type', 'payment')->sum('amount'), 2);

            return ['name' => $group->first()->customer_name, 'amount' => $balance, 'due' => $due];
        })->filter(fn ($row) => $row['amount'] > 0.009 && $row['due'] !== null && $row['due'] < $today)
            ->sortBy('due')->values();

        $dueSoon = $ledgerByCustomer->map(function ($group) use ($today, $dueSoonUntil) {
            $due = $group->where('type', 'utang')->filter(fn ($e) => $e->due_date !== null)
                ->map(fn ($e) => $e->due_date->format('Y-m-d'))->min();
            $balance = round($group->where('type', 'utang')->sum('amount') - $group->where('type', 'payment')->sum('amount'), 2);

            return ['name' => $group->first()->customer_name, 'amount' => $balance, 'due' => $due];
        })->filter(fn ($row) => $row['amount'] > 0.009 && $row['due'] !== null && $row['due'] >= $today && $row['due'] <= $dueSoonUntil)
            ->sortBy('due')->values();

        $paidThisMonth = $ledger->where('type', 'payment')->filter(fn ($e) => $e->date->isCurrentMonth())->sum('amount');

        $deadCutoff = now()->subDays(30);
        $lowStock = $products->filter(fn ($p) => $p->quantity <= $p->low_stock_threshold && $p->quantity > 0)->values();
        $outOfStock = $products->filter(fn ($p) => $p->quantity <= 0)->values();
        $deadStock = $products->filter(function ($p) use ($deadCutoff) {
            if ($p->quantity <= 0) {
                return false;
            }
            $anchor = $p->last_sold_at ?? $p->created_at;

            return $anchor !== null && $anchor->lt($deadCutoff);
        })->values();

        $topProducts = SalesAnalyticsService::topProducts($monthSales, 5);
        $soldQty = [];
        foreach ($monthSales as $sale) {
            foreach ($sale->items ?? [] as $line) {
                $key = $line['product_id'] ?? $line['name'];
                $soldQty[$key] = ($soldQty[$key] ?? 0) + (float) $line['quantity'];
            }
        }
        $slowMovers = $products->filter(fn ($p) => $p->quantity > 0)
            ->map(fn ($p) => [
                'name' => $p->name,
                'stock' => (float) $p->quantity,
                'unit' => $p->unit,
                'sold' => (float) ($soldQty[$p->id] ?? 0),
            ])->sortBy('sold')->take(5)->values();

        $monthByDay = $monthSales->groupBy(fn ($s) => Period::dayKey($s->date_time))
            ->map(fn ($g) => ['date' => Period::dayKey($g->first()->date_time), 'sales' => round($g->sum('total'), 2)])
            ->sortByDesc('sales')->values();
        $bestDay = $monthByDay->first();
        $worstDay = $monthByDay->sortBy('sales')->first();

        $series = collect(range(0, 13))->map(function ($i) use ($allSales) {
            $day = Period::today()->subDays(13 - $i);
            $key = Period::dayKey($day);
            $daySales = $allSales->filter(fn ($s) => Period::dayKey($s->date_time) === $key);

            return ['date' => $key, 'label' => $day->format('M d'), 'sales' => round($daySales->sum('total'), 2)];
        })->values()->all();

        $branches = $business->branches()->get()->map(function ($b) use ($business) {
            $sales = $business->sales()->active()->whereBranchId($b->id)
                ->where('date_time', '>=', Period::month())->get();
            $expenses = $business->expenses()->whereBranchId($b->id)
                ->where('date', '>=', Period::month()->toDateString())->get();
            $ledger = $business->utangEntries()->whereBranchId($b->id)->get();

            return [
                'name' => $b->name,
                'sales' => round($sales->sum('total'), 2),
                'profit' => round($sales->sum('total') - $sales->sum('total_cost') - $expenses->sum('amount'), 2),
                'txns' => $sales->count(),
                'utang' => round($ledger->where('type', 'utang')->sum('amount') - $ledger->where('type', 'payment')->sum('amount'), 2),
            ];
        })->values()->all();

        $profit = fn ($s, $e) => round($s->sum('total') - $s->sum('total_cost') - $e->sum('amount'), 2);

        return [
            'business' => [
                'name' => $business->name,
                'type' => $business->type,
                'location' => $business->location ?: '',
            ],
            'branch' => $branchName,
            'today' => [
                'sales' => round($todaySales->sum('total'), 2),
                'txns' => $todaySales->count(),
                'expenses' => round($todayExpenses->sum('amount'), 2),
                'profit' => $profit($todaySales, $todayExpenses),
            ],
            'yesterday' => [
                'sales' => round($yesterdaySales->sum('total'), 2),
                'txns' => $yesterdaySales->count(),
                'profit' => round($yesterdaySales->sum('total') - $yesterdaySales->sum('total_cost'), 2),
            ],
            'week' => [
                'sales' => round($weekSales->sum('total'), 2),
                'txns' => $weekSales->count(),
                'expenses' => round($weekExpenses->sum('amount'), 2),
                'profit' => $profit($weekSales, $weekExpenses),
            ],
            'month' => [
                'sales' => round($monthSales->sum('total'), 2),
                'txns' => $monthSales->count(),
                'expenses' => round($monthExpenses->sum('amount'), 2),
                'profit' => $profit($monthSales, $monthExpenses),
            ],
            'allTime' => [
                'sales' => round($allSales->sum('total'), 2),
                'txns' => $allSales->count(),
                'profit' => round($allSales->sum('total') - $allSales->sum('total_cost'), 2),
            ],
            'averageSale' => $monthSales->count() ? round($monthSales->sum('total') / $monthSales->count(), 2) : 0,
            'bestDay' => $bestDay,
            'worstDay' => $worstDay,
            'salesByDay' => $series,
            'topProducts' => collect($topProducts)->values()->all(),
            'slowMovers' => $slowMovers->all(),
            'lowStock' => $lowStock->map(fn ($p) => ['name' => $p->name, 'qty' => (float) $p->quantity, 'unit' => $p->unit, 'alert_at' => $p->low_stock_threshold])->all(),
            'outOfStock' => $outOfStock->map(fn ($p) => ['name' => $p->name, 'unit' => $p->unit])->all(),
            'deadStock' => $deadStock->map(fn ($p) => ['name' => $p->name, 'qty' => (float) $p->quantity, 'unit' => $p->unit])->all(),
            'stockValue' => round($products->sum(fn ($p) => $p->quantity * $p->cost_price), 2),
            'utang' => [
                'totalOutstanding' => round($balances->sum('amount'), 2),
                'peopleCount' => $balances->count(),
                'topOwers' => $balances->take(5)->all(),
                'allOwers' => $balances->all(),
                'lowestOwer' => $balances->last(),
                'overdue' => $overdue->all(),
                'dueSoon' => $dueSoon->all(),
                'paidThisMonth' => round($paidThisMonth, 2),
            ],
            'expenses' => [
                'monthTotal' => round($monthExpenses->sum('amount'), 2),
                'todayTotal' => round($todayExpenses->sum('amount'), 2),
                'byCategory' => collect(SalesAnalyticsService::expensesByCategory($monthExpenses))
                    ->map(fn ($amount, $name) => ['name' => $name, 'amount' => $amount])
                    ->sortByDesc('amount')->values()->all(),
            ],
            'branches' => $branches,
        ];
    }

    public function answer(Business $business, string $question, ?int $branchId = null): string
    {
        $context = $this->buildContext($business, $branchId);
        $language = $business->language === 'filipino' ? 'filipino' : 'english';

        // Deterministic first: exact numbers, no hallucination.
        $direct = $this->answerFromData($context, $question, $language);
        if ($direct !== null) {
            return $direct;
        }

        // Small talk and arithmetic stay offline: no key, no guessing.
        $chat = $this->conversational($context, $question, $language);
        if ($chat !== null) {
            return $chat;
        }

        if (config('services.gemini.key')) {
            $gemini = $this->askGemini($context, $question, $language);
            if ($gemini !== null) {
                return $gemini;
            }
        }

        if (config('services.assistant.url') && config('services.assistant.key')) {
            $llm = $this->askExternalLlm($context, $question, $language);
            if ($llm !== null) {
                return $llm;
            }
        }

        return $this->generalAnswer($context, $language);
    }

    /** Intent engine: answers only questions the snapshot can prove. */
    private function answerFromData(array $c, string $question, string $language): ?string
    {
        $q = mb_strtolower($question);
        $fil = $language === 'filipino';
        $has = fn (array $words) => (bool) array_filter($words, fn ($w) => str_contains($q, $w));
        $say = fn (string $en, string $ph) => $fil ? $ph : $en;
        $scopeEn = $c['branch'] ? ' in '.$c['branch'] : '';
        $scopePh = $c['branch'] ? ' sa '.$c['branch'] : '';

        $period = function () use ($c, $has): array {
            if ($has(['yesterday', 'kahapon'])) {
                return [$c['yesterday'], 'yesterday', 'kahapon'];
            }
            if ($has(['this week', 'ngayong linggo', 'week', 'linggo'])) {
                return [$c['week'], 'this week', 'ngayong linggo'];
            }
            if ($has(['all time', 'ever', 'lahat ng panahon', 'kailanman'])) {
                return [$c['allTime'], 'all time', 'mula noon'];
            }
            if ($has(['today', 'ngayon', 'ngayong araw'])) {
                return [$c['today'], 'today', 'ngayon'];
            }

            return [$c['month'], 'this month', 'ngayong buwan'];
        };

        /* ---------------- Utang / debts ---------------- */
        if ($has(['utang', 'utangan', 'nakautang', 'umutang', 'owe', 'owes', 'owed', 'debt', 'debts', 'singil'])) {
            $u = $c['utang'];
            if ($u['totalOutstanding'] <= 0) {
                return $say(
                    'No one owes you anything right now. The utang book is clean.',
                    'Wala kang nasingil ngayon — malinis ang utang book mo.'
                );
            }

            $wantsBiggest = $has(['biggest', 'most', 'highest', 'largest', 'pinakamalaki', 'pinakamalaking', 'malaki']);
            $wantsLowest = $has(['lowest', 'least', 'smallest', 'pinakamaliit', 'pinakamababa', 'maliit', 'kaunti']);
            $wantsOverdue = $has(['overdue', 'late', 'past due', 'lampas', 'huli', 'nakalipas']);
            $wantsDue = $has(['due soon', 'due', 'deadline', 'kailan', 'malapit']);
            $wantsPaid = $has(['paid', 'collected', 'bayad', 'nabayaran', 'kolekta']);
            $wantsCount = $has(['how many', 'ilan', 'count', 'people']);

            $formatOwer = fn (array $row) => $row['name'].' ('.$this->peso($row['amount']).')';

            // "How much does Maria owe?" — a named customer beats every other read.
            $named = collect($u['allOwers'])->first(
                fn ($row) => mb_strlen($row['name']) > 1 && str_contains($q, mb_strtolower($row['name']))
            );
            if ($named) {
                return $say(
                    $named['name'].' owes '.$this->peso($named['amount']).' ('.$u['peopleCount'].' customers owe '.$this->peso($u['totalOutstanding']).' in total).',
                    'May utang si '.$named['name'].' na '.$this->peso($named['amount']).' (kabuuang utang ng lahat: '.$this->peso($u['totalOutstanding']).').'
                );
            }

            if ($wantsBiggest && $wantsLowest) {
                $biggest = $u['topOwers'][0];
                $lowest = $u['lowestOwer'];

                return $say(
                    'Biggest utang: '.$formatOwer($biggest).'. Lowest utang still open: '.$formatOwer($lowest)
                        .'. Total outstanding: '.$this->peso($u['totalOutstanding']).' from '.$u['peopleCount'].' customers.',
                    'Pinakamalaking utang: '.$formatOwer($biggest).'. Pinakamaliit na bukas pa rin: '.$formatOwer($lowest)
                        .'. Kabuuang outstanding: '.$this->peso($u['totalOutstanding']).' mula sa '.$u['peopleCount'].' customers.'
                );
            }

            if ($wantsLowest && ! $wantsBiggest) {
                return $say(
                    'The lowest open utang is '.$formatOwer($u['lowestOwer'])
                        .'. Total outstanding: '.$this->peso($u['totalOutstanding']).'.',
                    'Ang pinakamaliit na bukas na utang ay '.$formatOwer($u['lowestOwer'])
                        .'. Kabuuang outstanding: '.$this->peso($u['totalOutstanding']).'.'
                );
            }

            if ($wantsBiggest) {
                return $say(
                    'The biggest utang is '.$formatOwer($u['topOwers'][0])
                        .'. Total outstanding: '.$this->peso($u['totalOutstanding']).' from '.$u['peopleCount'].' customers.',
                    'Ang pinakamalaking utang ay '.$formatOwer($u['topOwers'][0])
                        .'. Kabuuang outstanding: '.$this->peso($u['totalOutstanding']).' mula sa '.$u['peopleCount'].' customers.'
                );
            }

            if ($wantsOverdue) {
                if (! $u['overdue']) {
                    return $say(
                        'Nothing is overdue right now. Total outstanding is '.$this->peso($u['totalOutstanding']).'.',
                        'Walang overdue ngayon. Kabuuang outstanding: '.$this->peso($u['totalOutstanding']).'.'
                    );
                }
                $rows = collect($u['overdue'])->take(5)
                    ->map(fn ($row) => $row['name'].' — '.$this->peso($row['amount']).' (due '.$row['due'].')')
                    ->implode('; ');

                return $say(
                    'Overdue utang: '.$rows.'. Total overdue: '.$this->peso(collect($u['overdue'])->sum('amount')).'.',
                    'Mga overdue: '.$rows.'. Kabuuang overdue: '.$this->peso(collect($u['overdue'])->sum('amount')).'.'
                );
            }

            if ($wantsDue) {
                $overdue = collect($u['overdue'])->take(3)
                    ->map(fn ($row) => $row['name'].' ('.$this->peso($row['amount']).', due '.$row['due'].')');
                $soon = collect($u['dueSoon'])->take(3)
                    ->map(fn ($row) => $row['name'].' ('.$this->peso($row['amount']).', due '.$row['due'].')');
                $parts = [];
                if ($overdue->count()) {
                    $parts[] = ($fil ? 'Overdue: ' : 'Overdue: ').$overdue->implode('; ');
                }
                if ($soon->count()) {
                    $parts[] = ($fil ? 'Malapit nang due: ' : 'Due within 3 days: ').$soon->implode('; ');
                }
                if (! $parts) {
                    return $say(
                        'No utang is overdue or due within three days. Total outstanding: '.$this->peso($u['totalOutstanding']).'.',
                        'Walang overdue o malapit nang due sa loob ng tatlong araw. Kabuuang outstanding: '.$this->peso($u['totalOutstanding']).'.'
                    );
                }

                return implode(' ', $parts);
            }

            if ($wantsPaid) {
                return $say(
                    'You collected '.$this->peso($u['paidThisMonth']).' this month. '.$u['peopleCount']
                        .' customers still owe a total of '.$this->peso($u['totalOutstanding']).'.',
                    'Nakolekta ka ng '.$this->peso($u['paidThisMonth']).' ngayong buwan. May '.$u['peopleCount']
                        .' customers pang may utang, kabuuan '.$this->peso($u['totalOutstanding']).'.'
                );
            }

            if ($wantsCount) {
                return $say(
                    $u['peopleCount'].' customers owe money, totaling '.$this->peso($u['totalOutstanding']).'.',
                    $u['peopleCount'].' customers ang may utang, kabuuan '.$this->peso($u['totalOutstanding']).'.'
                );
            }

            $top = collect($u['topOwers'])->take(3)->map($formatOwer)->implode(', ');

            return $say(
                'Total outstanding: '.$this->peso($u['totalOutstanding']).' from '.$u['peopleCount'].' customers'
                    .($top ? '. Biggest: '.$top : '').'.',
                'Kabuuang outstanding: '.$this->peso($u['totalOutstanding']).' mula sa '.$u['peopleCount'].' customers'
                    .($top ? '. Pinakamalaki: '.$top : '').'.'
            );
        }

        /* ---------------- Dead / slow stock ---------------- */
        if ($has(['dead stock', 'not selling', 'not sell', 'slow', 'hindi nabebenta', 'walang benta', 'bumabagal', 'worst seller', 'worst-selling', 'least sold', 'pinakamabenta'])) {
            if ($has(['best', 'pinakamabenta'])) {
                // "pinakamabenta" means best seller; handled below.
            } else {
                if (! $c['deadStock']) {
                    $slow = collect($c['slowMovers'])->take(3)
                        ->map(fn ($p) => $p['name'].' ('.$p['sold'].' sold, '.$p['stock'].' '.$p['unit'].' left)')
                        ->implode(', ');

                    return $say(
                        'No stock has been idle for 30 days. Slowest movers this month: '.($slow ?: 'none yet').'.',
                        'Walang stock na 30 araw nang walang benta. Pinakamabagal ngayong buwan: '.($slow ?: 'wala pa').'.'
                    );
                }
                $list = collect($c['deadStock'])->map(fn ($p) => $p['name'].' ('.$p['qty'].' '.$p['unit'].')')->implode(', ');

                return $say(
                    'No sales in 30 days: '.$list.'.',
                    'Walang benta sa loob ng 30 araw: '.$list.'.'
                );
            }
        }

        /* ---------------- Best seller ---------------- */
        if ($has(['best seller', 'bestseller', 'best-selling', 'best selling', 'top seller', 'pinakamabenta', 'mabenta', 'fast moving'])) {
            if (! $c['topProducts']) {
                return $say(
                    'No sales yet this month, so there is no best seller yet.',
                    'Wala pang benta ngayong buwan, kaya wala pang best seller.'
                );
            }
            $rows = collect($c['topProducts'])->map(
                fn ($p) => $p['name'].' — '.$p['qty'].($fil ? ' nabenta' : ' sold').' ('.$this->peso($p['rev']).')'
            )->implode(', ');

            return $say(
                'Best sellers this month: '.$rows.'.',
                'Pinakamabenta ngayong buwan: '.$rows.'.'
            );
        }

        /* ---------------- Branch comparison ---------------- */
        if ($has(['branch', 'branches', 'sangay'])) {
            $branches = collect($c['branches'])->sortByDesc('sales')->values();
            if (! $branches->count()) {
                return $say('There is no branch data yet.', 'Wala pang branch data.');
            }
            $rows = $branches->map(
                fn ($b) => $b['name'].': '.$this->peso($b['sales']).' sales, '.$this->peso($b['profit']).' profit'
            )->implode('; ');
            $best = $branches->first();

            return $say(
                'This month by branch — '.$rows.'. Highest sales: '.$best['name'].'.',
                'Ngayong buwan kada branch — '.$rows.'. Pinakamataas ang benta sa '.$best['name'].'.'
            );
        }

        /* ---------------- Profit ---------------- */
        if ($has(['profit', 'kita', 'tubo', 'kinita', 'earn', 'earned', 'income'])) {
            [$window, $en, $ph] = $period();

            return $say(
                'Your profit '.$en.$scopeEn.' is '.$this->peso($window['profit']).' on '
                    .$this->peso($window['sales']).' in sales'.(array_key_exists('expenses', $window) ? ' after '.$this->peso($window['expenses']).' in expenses' : '').'.',
                'Ang kita mo '.$ph.$scopePh.' ay '.$this->peso($window['profit']).' mula sa '
                    .$this->peso($window['sales']).' na benta'.(array_key_exists('expenses', $window) ? ' matapos ang '.$this->peso($window['expenses']).' gastos' : '').'.'
            );
        }

        /* ---------------- Expenses ---------------- */
        if ($has(['expense', 'expenses', 'gastos', 'gasto', 'spent', 'spending'])) {
            if (! $c['expenses']['byCategory']) {
                return $say(
                    'No expenses recorded this month.',
                    'Walang gastos na naitala ngayong buwan.'
                );
            }
            $rows = collect($c['expenses']['byCategory'])->take(5)
                ->map(fn ($row) => $row['name'].' '.$this->peso($row['amount']))->implode(', ');
            $top = $c['expenses']['byCategory'][0];

            return $say(
                'Expenses this month total '.$this->peso($c['expenses']['monthTotal']).'. Biggest category: '
                    .$top['name'].' at '.$this->peso($top['amount']).'. Breakdown: '.$rows.'.',
                'Gastos ngayong buwan: '.$this->peso($c['expenses']['monthTotal']).'. Pinakamalaki: '
                    .$top['name'].' na '.$this->peso($top['amount']).'. Breakdown: '.$rows.'.'
            );
        }

        /* ---------------- Stock ---------------- */
        if ($has(['stock', 'inventory', 'imbentaryo', 'restock', 'kulang', 'maubos', 'ubos', 'out of stock', 'running low'])) {
            if ($has(['out of stock', 'ubos na', 'wala nang', 'zero'])) {
                if (! $c['outOfStock']) {
                    return $say(
                        'Nothing is out of stock right now.',
                        'Walang out of stock sa ngayon.'
                    );
                }
                $list = collect($c['outOfStock'])->map(fn ($p) => $p['name'])->implode(', ');

                return $say('Out of stock: '.$list.'.', 'Wala nang stock: '.$list.'.');
            }

            if ($has(['value', 'worth', 'halaga', 'puhunan'])) {
                return $say(
                    'Stock on hand is worth '.$this->peso($c['stockValue']).' at cost.',
                    'Ang stock mo ngayon ay nagkakahalaga ng '.$this->peso($c['stockValue']).' sa puhunan.'
                );
            }

            if (! $c['lowStock'] && ! $c['outOfStock']) {
                return $say(
                    'All stock levels are fine — nothing needs a restock today.',
                    'Okay lahat ng stock — walang kailangang i-restock ngayon.'
                );
            }

            $low = collect($c['lowStock'])->take(6)
                ->map(fn ($p) => $p['name'].': '.$p['qty'].' '.$p['unit'].' left (alert at '.$p['alert_at'].')')
                ->implode('; ');
            $out = collect($c['outOfStock'])->map(fn ($p) => $p['name'])->implode(', ');

            return $say(
                ($out ? 'Out of stock: '.$out.'. ' : '').($low ? 'Running low: '.$low.'.' : ''),
                ($out ? 'Wala nang stock: '.$out.'. ' : '').($low ? 'Mababa na ang stock: '.$low.'.' : '')
            );
        }

        /* ---------------- Sales ---------------- */
        if ($has(['sales', 'sell', 'sold', 'benta', 'nabenta', 'revenue', 'turnover'])) {
            if ($has(['best day', 'highest day', 'pinakamalakas na araw'])) {
                if (! $c['bestDay']) {
                    return $say('No sales yet this month.', 'Wala pang benta ngayong buwan.');
                }

                return $say(
                    'Your best day this month was '.$c['bestDay']['date'].' with '.$this->peso($c['bestDay']['sales']).' in sales.',
                    'Ang pinakamalakas na araw mo ngayong buwan ay '.$c['bestDay']['date'].' na may '.$this->peso($c['bestDay']['sales']).' benta.'
                );
            }

            if ($has(['average', 'avg', 'karaniwan'])) {
                return $say(
                    'The average sale this month is '.$this->peso($c['averageSale']).'.',
                    'Ang karaniwang benta ngayong buwan ay '.$this->peso($c['averageSale']).'.'
                );
            }

            [$window, $en, $ph] = $period();

            return $say(
                'Sales '.$en.$scopeEn.': '.$this->peso($window['sales']).' across '.$window['txns'].' transactions'
                    .(array_key_exists('profit', $window) ? '. Profit: '.$this->peso($window['profit']).'.' : '.'),
                'Benta '.$ph.$scopePh.': '.$this->peso($window['sales']).' sa '.$window['txns'].' transaksyon'
                    .(array_key_exists('profit', $window) ? '. Kita: '.$this->peso($window['profit']).'.' : '.')
            );
        }

        return null;
    }

    private function generalAnswer(array $c, string $language): string
    {
        $fil = $language === 'filipino';
        $scope = $c['branch'] ? ($fil ? ' sa '.$c['branch'] : ' in '.$c['branch']) : '';

        return $fil
            ? sprintf(
                'Ito ang sitwasyon ngayon%s: benta ngayong buwan %s, gastos %s, utang outstanding %s. Ngayong linggo: %s benta, %s kita. Subukan ang mga tanong tungkol sa utang, stock, best seller, gastos, o benta.',
                $scope,
                $this->peso($c['month']['sales']),
                $this->peso($c['month']['expenses']),
                $this->peso($c['utang']['totalOutstanding']),
                $this->peso($c['week']['sales']),
                $this->peso($c['week']['profit']),
            )
            : sprintf(
                'Here is where things stand%s: this month %s in sales, %s in expenses, %s utang outstanding. This week: %s in sales, %s profit. Try asking about utang, stock, best sellers, expenses, or sales.',
                $scope,
                $this->peso($c['month']['sales']),
                $this->peso($c['month']['expenses']),
                $this->peso($c['utang']['totalOutstanding']),
                $this->peso($c['week']['sales']),
                $this->peso($c['week']['profit']),
            );
    }

    /**
     * Small talk plus quick arithmetic. Runs after the data intents so a
     * business question always keeps its exact numbers, and before any LLM so
     * "what is 1+1" still gets a straight answer with no API key.
     */
    private function conversational(array $c, string $question, string $language): ?string
    {
        $q = trim(mb_strtolower($question));
        $fil = $language === 'filipino';
        $say = fn (string $en, string $ph): string => $fil ? $ph : $en;

        if ($q === '') {
            return null;
        }

        $math = $this->solveMath($q, $fil);
        if ($math !== null) {
            return $math;
        }

        $word = fn (string $w): bool => (bool) preg_match('/(?<![a-z])'.preg_quote($w, '/').'(?![a-z])/u', $q);
        $any = fn (array $words): bool => (bool) array_filter($words, $word);
        $short = mb_strlen($q) <= 48;

        if ($short && $any(['how are you', 'kumusta ka', 'kamusta ka', 'how is it going', "how's it going", 'musta'])) {
            return $say(
                'I am doing well, thanks for asking! Today you have '.$this->peso($c['today']['sales']).' in sales from '.$c['today']['txns'].' transactions. How can I help?',
                'Mabuti naman, salamat sa pagtanong! Ngayon may '.$this->peso($c['today']['sales']).' kang benta mula sa '.$c['today']['txns'].' transaksyon. Ano ang maitutulong ko?'
            );
        }

        if ($short && $any(['hi', 'hello', 'hey', 'yo', 'kumusta', 'kamusta', 'good morning', 'good afternoon', 'good evening', 'magandang umaga', 'magandang hapon', 'magandang gabi'])) {
            return $say(
                'Hi! I am here. Ask me about your sales, utang, stock or expenses, or throw me a quick sum like 1+1. How can I help?',
                'Kumusta! Nandito ako. Itanong mo ang benta, utang, stock o gastos mo, o subukan ang bilisang math tulad ng 1+1.'
            );
        }

        if ($short && $any(['who are you', 'what are you', 'your name', 'ano ka', 'sino ka', 'pangalan mo'])) {
            return $say(
                'I am CashIko, your shop assistant. I read your sales, utang, stock and expenses so you do not have to — and yes, I can do quick math like 1+1 too.',
                'Ako si CashIko, ang assistant ng tindahan mo. Binabasa ko ang benta, utang, stock at gastos mo — at oo, kaya ko rin ang simpleng math tulad ng 1+1.'
            );
        }

        if ($short && $any(['what can you do', 'help', 'tulong', 'ano ang kaya mo', 'how can you help'])) {
            return $say(
                'Ask me: biggest or lowest utang, what is running low, best seller, branch comparison, profit or expenses for today, this week or this month. I can also handle quick sums, dates and small talk.',
                'Itanong mo: pinakamalaking o pinakamaliit na utang, anong malapit nang maubos, best seller, paghahambing ng branches, kita o gastos ngayon, ngayong linggo o ngayong buwan. Kaya ko rin ang math, petsa at simpleng usapan.'
            );
        }

        if ($short && $any(['thank you', 'thanks', 'salamat', 'thankyou'])) {
            return $say(
                'You are welcome! Anything else you want to check?',
                'Walang anuman! May iba ka pa bang gustong tingnan?'
            );
        }

        if ($short && $any(['goodbye', 'bye', 'see you', 'paalam', 'hanggang'])) {
            return $say(
                'See you! I will keep an eye on the numbers for you.',
                'Paalam! Bantay ko ang mga numero mo.'
            );
        }

        if ($short && $any(['what time', 'the time', 'anong oras', 'oras na'])) {
            return $say(
                'It is '.now()->format('g:i A').' on '.now()->format('l, F j, Y').'.',
                'Ika-'.now()->format('g:i A').' ngayong '.now()->translatedFormat('l, F j, Y').'.'
            );
        }

        if ($short && $any(['what date', "today's date", 'what day', 'anong petsa', 'anong araw', 'date today'])) {
            return $say(
                'Today is '.now()->format('l, F j, Y').'.',
                'Ngayon ay '.now()->translatedFormat('l, F j, Y').'.'
            );
        }

        return null;
    }

    /** Solves "what is 1+1", "15% of 200" and "2 + 3 * 4" without eval(). */
    private function solveMath(string $q, bool $fil): ?string
    {
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:%|percent)\s*(?:of|ng)\s*(\d+(?:\.\d+)?)/u', $q, $m)) {
            $value = (float) $m[1] / 100 * (float) $m[2];

            return $m[1].'% '.($fil ? 'ng ' : 'of ').$m[2].' = '.$this->formatNumber($value).'.';
        }

        $text = str_replace([',', '×', '÷'], ['', '*', '/'], $q);
        $text = preg_replace(
            ['/\b(what is the answer to|whats the answer to|what is|whats|what\'s|how much is|calculate|compute|solve|please|po|nga|ano ang|magkano ang)\b/u',
             '/\b(divided by|divide by|over)\b/u',
             '/\b(multiplied by|multiply by|times)\b/u',
             '/\b(plus|added to|add)\b/u',
             '/\b(minus|subtract)\b/u'],
            [' ', '/', '*', '+', '-'],
            $text
        );
        $text = preg_replace('/(?<=\d)\s*x\s*(?=\d)/u', '*', $text);

        $candidates = [];
        preg_match_all('/[\d.+\-*\/^()\s]+/', $text, $matches);
        foreach ($matches[0] as $candidate) {
            $expr = trim(preg_replace('/\s+/', ' ', $candidate));
            if (preg_match('/\d/', $expr) && preg_match('/[+\-*\/^]/', $expr)) {
                $candidates[] = $expr;
            }
        }

        foreach ($candidates as $expr) {
            // A phone number or date is not a sum: three or more groups with a
            // leading zero is almost always one.
            $groups = preg_split('/[^0-9.]+/', $expr, -1, PREG_SPLIT_NO_EMPTY);
            $phoneLike = count($groups) >= 3 && ! str_contains($expr, '(')
                && (bool) array_filter($groups, fn ($g) => strlen($g) > 1 && $g[0] === '0');
            if ($phoneLike) {
                continue;
            }

            $value = $this->evaluateMath($expr);
            if ($value === null) {
                continue;
            }

            if (is_nan($value)) {
                return $fil ? 'Hindi mo maaaring hatiin sa zero.' : 'You cannot divide by zero.';
            }

            if (! is_finite($value)) {
                continue;
            }

            $pretty = preg_replace('/([+\-*\/^])/u', ' $1 ', $expr);
            $pretty = trim(preg_replace('/\s+/', ' ', $pretty));

            return $pretty.' = '.$this->formatNumber($value).'.';
        }

        return null;
    }

    private function evaluateMath(string $expr): ?float
    {
        $i = 0;
        $value = $this->parseSum($expr, $i);
        if ($value === null) {
            return null;
        }
        $this->skipSpaces($expr, $i);

        return $i === strlen($expr) ? $value : null;
    }

    private function skipSpaces(string $s, int &$i): void
    {
        $length = strlen($s);
        while ($i < $length && ctype_space($s[$i])) {
            $i++;
        }
    }

    private function parseSum(string $s, int &$i): ?float
    {
        $left = $this->parseProduct($s, $i);
        if ($left === null) {
            return null;
        }

        while (true) {
            $this->skipSpaces($s, $i);
            if ($i >= strlen($s) || ($s[$i] !== '+' && $s[$i] !== '-')) {
                break;
            }
            $op = $s[$i++];
            $right = $this->parseProduct($s, $i);
            if ($right === null) {
                return null;
            }
            $left = $op === '+' ? $left + $right : $left - $right;
        }

        return $left;
    }

    private function parseProduct(string $s, int &$i): ?float
    {
        $left = $this->parsePower($s, $i);
        if ($left === null) {
            return null;
        }

        while (true) {
            $this->skipSpaces($s, $i);
            if ($i >= strlen($s) || ($s[$i] !== '*' && $s[$i] !== '/')) {
                break;
            }
            $op = $s[$i++];
            $right = $this->parsePower($s, $i);
            if ($right === null) {
                return null;
            }
            if ($op === '/') {
                if (abs($right) < 1e-12) {
                    return NAN;
                }
                $left /= $right;
            } else {
                $left *= $right;
            }
        }

        return $left;
    }

    private function parsePower(string $s, int &$i): ?float
    {
        $base = $this->parseFactor($s, $i);
        if ($base === null) {
            return null;
        }

        $this->skipSpaces($s, $i);
        if ($i < strlen($s) && $s[$i] === '^') {
            $i++;
            $exponent = $this->parsePower($s, $i);

            return $exponent === null ? null : $base ** $exponent;
        }

        return $base;
    }

    private function parseFactor(string $s, int &$i): ?float
    {
        $this->skipSpaces($s, $i);
        if ($i >= strlen($s)) {
            return null;
        }

        $char = $s[$i];
        if ($char === '-') {
            $i++;
            $value = $this->parseFactor($s, $i);

            return $value === null ? null : -$value;
        }
        if ($char === '+') {
            $i++;

            return $this->parseFactor($s, $i);
        }
        if ($char === '(') {
            $i++;
            $value = $this->parseSum($s, $i);
            if ($value === null) {
                return null;
            }
            $this->skipSpaces($s, $i);
            if ($i >= strlen($s) || $s[$i] !== ')') {
                return null;
            }
            $i++;

            return $value;
        }
        if (preg_match('/\G\d+(?:\.\d+)?|\.\d+/', $s, $m, 0, $i)) {
            $i += strlen($m[0]);

            return (float) $m[0];
        }

        return null;
    }

    private function formatNumber(float $n): string
    {
        $rounded = round($n, 6);
        if (abs($rounded - round($rounded)) < 0.0000005) {
            return number_format($rounded, 0, '.', ',');
        }

        return rtrim(rtrim(number_format($rounded, 6, '.', ','), '0'), '.');
    }

    private function peso($n): string
    {
        $value = round((float) $n, 2);

        return ($value < 0 ? '-₱' : '₱').number_format(abs($value), 2);
    }

    private function askGemini(array $context, string $question, string $language): ?string
    {
        if (! app('config')->get('services'.'.gemini.key')) {
            return null;
        }

        $models = array_unique(array_filter([
            config('services.gemini.model'),
            'gemini-3.8-flash',
            'gemini-3.6-flash',
            'gemini-3.5-flash-lite',
        ]));

        foreach ($models as $model) {
            try {
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

                $response = Http::withHeaders([
                    'Content-Type' => 'application/json',
                    'x-goog-api-key' => app('config')->get('services'.'.gemini.key'),
                ])
                    ->timeout(30)
                    ->post($url, [
                        'systemInstruction' => [
                            'parts' => [
                                ['text' => $this->systemPrompt($language)],
                            ],
                        ],
                        'contents' => [
                            [
                                'role' => 'user',
                                'parts' => [
                                    ['text' => "Business data JSON:\n".json_encode($context)."\n\nQuestion: {$question}"],
                                ],
                            ],
                        ],
                        'generationConfig' => [
                            'maxOutputTokens' => 256,
                            'temperature' => 0.2,
                        ],
                    ]);

                if ($response->successful()) {
                    // Gemini 3.x can return thought parts first; keep only the answer text.
                    $parts = $response->json('candidates.0.content.parts', []);
                    $content = collect($parts)
                        ->reject(fn ($part) => ! empty($part['thought']))
                        ->pluck('text')
                        ->filter()
                        ->implode('');
                    if ($content !== '') {
                        return trim($content);
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return null;
    }

    private function askExternalLlm(array $context, string $question, string $language): ?string
    {
        try {
            $response = Http::withToken(config('services.assistant.key'))
                ->timeout(30)
                ->post(rtrim(config('services.assistant.url'), '/').'/chat/completions', [
                    'model' => config('services.assistant.model', 'gpt-4o-mini'),
                    'max_tokens' => 256,
                    'temperature' => 0.2,
                    'messages' => [
                        ['role' => 'system', 'content' => $this->systemPrompt($language)],
                        ['role' => 'user', 'content' => "Business data JSON:\n".json_encode($context)."\n\nQuestion: {$question}"],
                    ],
                ]);

            if ($response->successful()) {
                $content = $response->json('choices.0.message.content');
                if ($content) {
                    return $content;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    private function systemPrompt(string $language): string
    {
        $base = 'You are CashIko, a precise business assistant for a Filipino small business owner. '
            .'Answer only from the business data provided; never invent numbers. Keep answers under 100 words, '
            .'use short sentences and peso amounts with the ₱ sign. State the branch scope when one is given. '
            .'If the data does not contain the answer, say so plainly. Do not add generic tips.';

        return $base.($language === 'filipino'
            ? ' Reply in Filipino/Taglish, the way a friendly tindera would talk.'
            : ' Reply in English, even when the question is written in Filipino or Taglish.');
    }
}

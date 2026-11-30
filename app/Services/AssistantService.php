<?php

namespace App\Services;

use App\Models\Business;
use App\Support\Period;
use Illuminate\Support\Facades\Http;

/**
 * "Tanong kay CashIko" (§11.1). Defaults to Google Gemini when GEMINI_API_KEY
 * is set (sharing the same key as Riff Note AI). Can also use generic OpenAI-compatible
 * endpoints (ASSISTANT_URL + ASSISTANT_KEY); without any key, a deterministic
 * summarizer answers from the same context snapshot in the app language.
 */
class AssistantService
{
    public function buildContext(Business $business): array
    {
        $analytics = new SalesAnalyticsService;

        $todaySales = $business->sales()->active()->where('date_time', '>=', Period::today())->get();
        $weekSales = $business->sales()->active()->where('date_time', '>=', Period::week())->get();
        $monthSales = $business->sales()->active()->where('date_time', '>=', Period::month())->get();
        $monthExpenses = $business->expenses()->where('date', '>=', Period::month()->toDateString())->get();

        $entries = $business->utangEntries()->get();
        $owers = $entries->groupBy('customer_name')->map(function ($g) {
            return round($g->where('type', 'utang')->sum('amount') - $g->where('type', 'payment')->sum('amount'), 2);
        })->filter(fn ($b) => $b > 0.009)->sortDesc();

        $deadCutoff = now()->subDays(30);
        $products = $business->products()->get();

        return [
            'business' => [
                'name' => $business->name,
                'type' => $business->type,
                'location' => $business->location ?: '',
            ],
            'today' => [
                'sales' => round($todaySales->sum('total'), 2),
                'txns' => $todaySales->count(),
                'profit' => round(
                    $todaySales->sum('total') - $todaySales->sum('total_cost')
                    - $business->expenses()->where('date', '>=', Period::today()->toDateString())->sum('amount'), 2
                ),
            ],
            'week' => [
                'sales' => round($weekSales->sum('total'), 2),
                'profit' => round(
                    $weekSales->sum('total') - $weekSales->sum('total_cost')
                    - $business->expenses()->where('date', '>=', Period::week()->toDateString())->sum('amount'), 2
                ),
            ],
            'month' => [
                'sales' => round($monthSales->sum('total'), 2),
                'expenses' => round($monthExpenses->sum('amount'), 2),
                'profit' => round(
                    $monthSales->sum('total') - $monthSales->sum('total_cost') - $monthExpenses->sum('amount'), 2
                ),
            ],
            'topProducts' => collect($analytics->topProducts($monthSales, 5))->values()->all(),
            'lowStock' => $products->filter(fn ($p) => $p->quantity <= $p->low_stock_threshold)
                ->values()->map(fn ($p) => ['name' => $p->name, 'qty' => $p->quantity, 'unit' => $p->unit])->all(),
            'utang' => [
                'totalOutstanding' => round(
                    $entries->where('type', 'utang')->sum('amount') - $entries->where('type', 'payment')->sum('amount'), 2
                ),
                'topOwers' => $owers->take(5)->map(fn ($amount, $name) => ['name' => $name, 'amount' => $amount])->values()->all(),
            ],
            'branches' => $business->branches()->get()->map(function ($b) use ($monthSales) {
                return ['name' => $b->name, 'sales' => round($monthSales->where('branch_id', $b->id)->sum('total'), 2)];
            })->values()->all(),
            'paymentTypes' => collect($analytics->byPayment($monthSales))
                ->union(['cash' => 0, 'gcash' => 0, 'maya' => 0, 'utang' => 0])->all(),
            'deadStock' => $products->filter(function ($p) use ($deadCutoff) {
                if ($p->quantity <= 0) {
                    return false;
                }
                $anchor = $p->last_sold_at ?? $p->created_at;

                return $anchor !== null && $anchor->lt($deadCutoff);
            })->values()->map(fn ($p) => ['name' => $p->name, 'qty' => $p->quantity, 'unit' => $p->unit])->all(),
        ];
    }

    public function answer(Business $business, string $question): string
    {
        $context = $this->buildContext($business);
        $language = $business->language === 'filipino' ? 'filipino' : 'english';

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

        return $this->fallbackAnswer($context, $question, $language);
    }

    private function askGemini(array $context, string $question, string $language): ?string
    {
        $apiKey = config('services.gemini.key');
        if (! $apiKey) {
            return null;
        }

        // Newest flash first: better reasoning than 1.5 while staying on the
        // free tier. Each entry is tried in order if the previous one is
        // unavailable or rate-limited.
        $models = array_unique(array_filter([
            config('services.gemini.model'),
            'gemini-2.5-flash',
            'gemini-2.0-flash',
            'gemini-1.5-flash',
        ]));

        foreach ($models as $model) {
            try {
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

                $response = Http::withHeaders([
                    'Content-Type' => 'application/json',
                    'x-goog-api-key' => $apiKey,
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
                    ]);

                if ($response->successful()) {
                    $content = $response->json('candidates.0.content.parts.0.text');
                    if ($content) {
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
        $base = 'You are CashIko, a friendly business assistant for a Filipino small business owner. '
            .'Answer only from the business data provided; never invent numbers. Keep answers under 120 words, '
            .'use short sentences and peso amounts with the ₱ sign. If the data does not contain the answer, say so. '
            .'When useful, end with one short practical tip.';

        return $base.($language === 'filipino'
            ? ' Reply in Filipino/Taglish, the way a friendly tindera would talk.'
            : ' Reply in English, even when the question is written in Filipino or Taglish.');
    }

    private function degradePeso($n): string
    {
        return '₱'.number_format(round($n, 2), 2);
    }

    private function fallbackAnswer(array $c, string $q, string $language): string
    {
        $q = mb_strtolower($q);
        $fil = $language === 'filipino';
        $tip = $this->tip($c, $fil);

        if (str_contains($q, 'profit') || str_contains($q, 'kumita') || str_contains($q, 'kita') || str_contains($q, 'earn')) {
            return $fil
                ? sprintf(
                    'Kumita ka ng %s ngayong linggo (%s benta). Ngayong buwan: %s kita, %s gastos. %s',
                    $this->degradePeso($c['week']['profit']),
                    $this->degradePeso($c['week']['sales']),
                    $this->degradePeso($c['month']['profit']),
                    $this->degradePeso($c['month']['expenses']),
                    $tip
                )
                : sprintf(
                    'You made %s profit this week on %s in sales. This month: %s profit after %s in expenses. %s',
                    $this->degradePeso($c['week']['profit']),
                    $this->degradePeso($c['week']['sales']),
                    $this->degradePeso($c['month']['profit']),
                    $this->degradePeso($c['month']['expenses']),
                    $tip
                );
        }

        if (str_contains($q, 'utang') || str_contains($q, 'owe') || str_contains($q, 'debt')) {
            if (! $c['utang']['topOwers']) {
                return $fil
                    ? 'Wala nang utang — malinis ang libro mo ngayon! '.$tip
                    : 'No utang left — your book is clean today! '.$tip;
            }
            $names = collect($c['utang']['topOwers'])
                ->map(fn ($o) => $o['name'].' ('.$this->degradePeso($o['amount']).')')
                ->implode(', ');

            return $fil
                ? sprintf('Ang pinakamalaking utang sa ngayon: %s. Kabuuang outstanding: %s. %s', $names, $this->degradePeso($c['utang']['totalOutstanding']), $tip)
                : sprintf('Biggest utang right now: %s. Total outstanding: %s. %s', $names, $this->degradePeso($c['utang']['totalOutstanding']), $tip);
        }

        if (str_contains($q, 'stock') || str_contains($q, 'maubos') || str_contains($q, 'kulang') || str_contains($q, 'run out') || str_contains($q, 'restock')) {
            if (! $c['lowStock']) {
                return $fil
                    ? 'Okay lahat ng stock — walang kailangang i-restock ngayon. '.$tip
                    : 'All stock levels are fine — nothing needs a restock today. '.$tip;
            }
            $list = collect($c['lowStock'])
                ->map(fn ($p) => $fil
                    ? sprintf('%s: %s %s na lang', $p['name'], $p['qty'], $p['unit'])
                    : sprintf('%s: only %s %s left', $p['name'], $p['qty'], $p['unit']))
                ->implode(' · ');

            return ($fil ? 'Mga malapit nang maubos: ' : 'Running low: ').$list.' '.$tip;
        }

        if (str_contains($q, 'best') || str_contains($q, 'mabiling') || str_contains($q, 'top seller')) {
            if (! $c['topProducts']) {
                return $fil
                    ? 'Wala pang benta ngayong buwan — pero malapit na ang best seller chart mo. '.$tip
                    : 'No sales yet this month, so there is no best seller yet. '.$tip;
            }
            $rows = collect($c['topProducts'])
                ->map(fn ($p) => sprintf('%s — %s (%s)', $p['name'], $p['qty'].($fil ? ' nabenta' : ' sold'), $this->degradePeso($p['rev'])))
                ->implode(', ');

            return ($fil ? 'Best seller ngayong buwan: ' : 'Best sellers this month: ').$rows.' '.$tip;
        }

        if (str_contains($q, 'kahapon') || str_contains($q, 'yesterday')) {
            return $fil
                ? sprintf('Benta ngayon: %s (%s transaksyon). Para sa eksaktong breakdown kahapon, tingnan ang Daily Summary. %s', $this->degradePeso($c['today']['sales']), $c['today']['txns'], $tip)
                : sprintf('Sales today: %s across %s transactions. For the exact breakdown yesterday, open Daily Summary. %s', $this->degradePeso($c['today']['sales']), $c['today']['txns'], $tip);
        }

        if (str_contains($q, 'branch')) {
            $rows = collect($c['branches'])->sortByDesc('sales')
                ->map(fn ($b) => sprintf('%s: %s', $b['name'], $this->degradePeso($b['sales'])))
                ->implode(', ');

            return ($fil ? 'Sales kada branch ngayong buwan: ' : 'Sales by branch this month: ').$rows.' '.$tip;
        }

        if (str_contains($q, 'dead') || str_contains($q, 'nabebenta') || str_contains($q, 'slow') || str_contains($q, 'not selling')) {
            if (! $c['deadStock']) {
                return $fil
                    ? 'Good news: walang dead stock ngayon — lahat kumikilos! '.$tip
                    : 'Good news: no dead stock right now — everything is moving. '.$tip;
            }
            $list = collect($c['deadStock'])
                ->map(fn ($p) => sprintf('%s (%s %s)', $p['name'], $p['qty'], $p['unit']))
                ->implode(', ');

            return ($fil ? 'Walang benta sa loob ng 30 araw: ' : 'No sales in 30 days: ').$list.' '.$tip;
        }

        return $fil
            ? sprintf(
                'Ito ang sitwasyon ngayon: benta ngayong buwan %s, gastos %s, utang outstanding %s. '
                    .'Ang benta ngayong linggo ay %s (%s kita). Tungkol sa tanong na "%s", wala akong nakitang datos dito — '
                    .'subukan ang mga tanong tungkol sa kita, utang, stock, o best seller. %s',
                $this->degradePeso($c['month']['sales']),
                $this->degradePeso($c['month']['expenses']),
                $this->degradePeso($c['utang']['totalOutstanding']),
                $this->degradePeso($c['week']['sales']),
                $this->degradePeso($c['week']['profit']),
                $q,
                $tip
            )
            : sprintf(
                'Here is where things stand: this month %s in sales, %s in expenses, %s utang outstanding. '
                    .'This week you sold %s (%s profit). I found nothing in the data about "%s" — '
                    .'try asking about profit, utang, stock, or best sellers. %s',
                $this->degradePeso($c['month']['sales']),
                $this->degradePeso($c['month']['expenses']),
                $this->degradePeso($c['utang']['totalOutstanding']),
                $this->degradePeso($c['week']['sales']),
                $this->degradePeso($c['week']['profit']),
                $q,
                $tip
            );
    }

    private function tip(array $c, bool $fil = false): string
    {
        if ($c['lowStock']) {
            return $fil
                ? 'Tip: i-restock ang mabibili habang available — bago maubos.'
                : 'Tip: restock the fast movers while your supplier still has them.';
        }
        if ($c['utang']['topOwers']) {
            return $fil
                ? 'Tip: bisitahin ang Utang page at mag-send ng gentle reminder ngayong linggo.'
                : 'Tip: open the Utang page and send one gentle reminder this week.';
        }

        return $fil
            ? 'Tip: tingnan ang Sales page paminsan-minsan, lalo na ang kita bawat araw.'
            : 'Tip: check the Sales page now and then — daily profit is the number that matters.';
    }
}

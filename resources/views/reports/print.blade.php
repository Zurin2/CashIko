<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $business->name }} — {{ __('Sales Report') }} ({{ $rangeLabel }})</title>
    <style>
        @page { size: A4; margin: 14mm 14mm 16mm; }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: 'Inter Tight', 'Helvetica Neue', Arial, sans-serif;
            font-size: 10.5pt;
            line-height: 1.45;
            color: #1c2b25;
            background: #f6f4ef;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .sheet {
            width: 182mm;
            min-height: 265mm;
            margin: 10mm auto;
            padding: 14mm;
            background: #fff;
            box-shadow: 0 6px 24px rgba(20, 40, 32, .12);
        }

        /* Screen-only toolbar */
        .toolbar {
            position: sticky;
            top: 0;
            z-index: 10;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
            padding: 8px 12px;
            background: #f6f4ef;
            border-bottom: 1px solid #e5e0d6;
        }
        .toolbar button {
            font: inherit;
            font-weight: 600;
            padding: 8px 16px;
            border-radius: 8px;
            border: 1px solid #d9d3c7;
            background: #fff;
            color: #1c2b25;
            cursor: pointer;
        }
        .toolbar button.primary { background: #1c4b3a; border-color: #1c4b3a; color: #fff; }

        /* Document header */
        .doc-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            padding-bottom: 10px;
            border-bottom: 2px solid #1c4b3a;
        }
        .brand {
            font-size: 9pt;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: #6b7d74;
        }
        .doc-head h1 {
            margin: 2px 0 0;
            font-size: 20pt;
            line-height: 1.1;
            font-weight: 800;
            color: #1c4b3a;
        }
        .doc-head .meta { text-align: right; font-size: 9pt; color: #5d6b64; }
        .doc-head .meta strong { display: block; font-size: 11pt; color: #1c2b25; }

        .period {
            display: flex;
            flex-wrap: wrap;
            gap: 4px 18px;
            margin: 8px 0 16px;
            font-size: 9pt;
            color: #5d6b64;
        }
        .period b { color: #1c2b25; font-weight: 600; }

        /* KPI strip */
        .kpis {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            border: 1px solid #ddd7cb;
            border-radius: 6px;
            overflow: hidden;
            margin-bottom: 18px;
        }
        .kpi { padding: 9px 10px; border-right: 1px solid #ddd7cb; }
        .kpi:last-child { border-right: 0; }
        .kpi .k { font-size: 7.5pt; text-transform: uppercase; letter-spacing: .06em; color: #7a877f; font-weight: 700; }
        .kpi .v { margin-top: 3px; font-size: 12pt; font-weight: 800; color: #1c2b25; }
        .kpi.emphasis { background: #eef4f0; }
        .kpi.emphasis .v { color: #1c4b3a; }

        /* Sections */
        section { margin-bottom: 16px; page-break-inside: avoid; }
        h2 {
            margin: 0 0 6px;
            font-size: 10pt;
            font-weight: 800;
            color: #1c2b25;
            padding-bottom: 3px;
            border-bottom: 1px solid #e5e0d6;
        }
        .split { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }

        table { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
        th {
            text-align: left;
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: .05em;
            color: #7a877f;
            font-weight: 700;
            padding: 4px 6px;
            border-bottom: 1px solid #ddd7cb;
        }
        td { padding: 4px 6px; border-bottom: 1px solid #f0ece3; }
        tbody tr:last-child td { border-bottom: 0; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .muted { color: #7a877f; }
        .empty { padding: 8px 6px; color: #8a958e; font-style: italic; }
        .total-row td { font-weight: 800; border-top: 1px solid #ddd7cb; border-bottom: 0; padding-top: 6px; }

        .note {
            margin-top: 4px;
            font-size: 8.5pt;
            color: #7a877f;
        }

        footer {
            margin-top: 18px;
            padding-top: 8px;
            border-top: 1px solid #e5e0d6;
            display: flex;
            justify-content: space-between;
            font-size: 8pt;
            color: #8a958e;
        }

        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
            section { page-break-inside: avoid; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <button type="button" onclick="window.close()">{{ __('Close') }}</button>
    <button type="button" class="primary" onclick="window.print()">{{ __('Print / Save as PDF') }}</button>
</div>

<div class="sheet">
    <header class="doc-head">
        <div>
            <div class="brand">CashIko</div>
            <h1>{{ $business->name }}</h1>
            <div class="muted" style="font-size:9pt">{{ $business->type }}@if ($business->location) · {{ $business->location }}@endif</div>
        </div>
        <div class="meta">
            <strong>{{ __('Sales Report') }}</strong>
            {{ $rangeLabel }}
        </div>
    </header>

    <div class="period">
        <span>{{ __('Period') }}: <b>{{ $start->format('M j, Y') }}</b> – <b>{{ now()->format('M j, Y') }}</b></span>
        <span>{{ __('Branch') }}: <b>{{ $branchName ?: __('All branches') }}</b></span>
        <span>{{ __('Transactions') }}: <b>{{ number_format($txnCount) }}</b></span>
        <span>{{ __('Generated') }}: <b>{{ $generatedAt->format('M j, Y g:i A') }}</b></span>
    </div>

    <div class="kpis">
        <div class="kpi">
            <div class="k">{{ __('Sales') }}</div>
            <div class="v">₱{{ number_format($profit['sales'], 2) }}</div>
        </div>
        <div class="kpi">
            <div class="k">{{ __('Cost of goods') }}</div>
            <div class="v">₱{{ number_format($profit['cost'], 2) }}</div>
        </div>
        <div class="kpi">
            <div class="k">{{ __('Expenses') }}</div>
            <div class="v">₱{{ number_format($profit['expenses'], 2) }}</div>
        </div>
        <div class="kpi emphasis">
            <div class="k">{{ __('Net profit') }}</div>
            <div class="v">₱{{ number_format($profit['realProfit'], 2) }}</div>
        </div>
        <div class="kpi">
            <div class="k">{{ __('Margin') }}</div>
            <div class="v">{{ number_format($profit['margin'], 1) }}%</div>
        </div>
    </div>

    <section>
        <h2>{{ __('Sales, last 7 days') }}</h2>
        <table>
            <thead>
                <tr>
                    <th>{{ __('Date') }}</th>
                    <th class="num">{{ __('Sales') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($trend as $day)
                    <tr>
                        <td>{{ $day['label'] }}</td>
                        <td class="num">₱{{ number_format($day['sales'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="2" class="empty">{{ __('No sales in this period.') }}</td></tr>
                @endforelse
            </tbody>
            @if (count($trend))
                <tfoot>
                    <tr class="total-row">
                        <td>{{ __('Total') }}</td>
                        <td class="num">₱{{ number_format(collect($trend)->sum('sales'), 2) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </section>

    <div class="split">
        <section>
            <h2>{{ __('Best sellers') }}</h2>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Product') }}</th>
                        <th class="num">{{ __('Qty') }}</th>
                        <th class="num">{{ __('Revenue') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($topProducts as $p)
                        <tr>
                            <td>{{ $p['name'] }}</td>
                            <td class="num">{{ rtrim(rtrim(number_format($p['qty'], 2), '0'), '.') }}</td>
                            <td class="num">₱{{ number_format($p['rev'], 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty">{{ __('No sales in this period.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <section>
            <h2>{{ __('Payments') }}</h2>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Method') }}</th>
                        <th class="num">{{ __('Amount') }}</th>
                        <th class="num">{{ __('Share') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($payments as $method => $amount)
                        <tr>
                            <td>{{ \App\Support\Payment::label($method) }}</td>
                            <td class="num">₱{{ number_format($amount, 2) }}</td>
                            <td class="num">{{ $profit['sales'] > 0 ? number_format($amount / $profit['sales'] * 100, 1) : '0.0' }}%</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty">{{ __('No sales in this period.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>

    <div class="split">
        <section>
            <h2>{{ __('Expenses by category') }}</h2>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Category') }}</th>
                        <th class="num">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($expensesByCategory as $category => $amount)
                        <tr>
                            <td>{{ $category }}</td>
                            <td class="num">₱{{ number_format($amount, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="2" class="empty">{{ __('No expenses in this period.') }}</td></tr>
                    @endforelse
                </tbody>
                @if (count($expensesByCategory))
                    <tfoot>
                        <tr class="total-row">
                            <td>{{ __('Total') }}</td>
                            <td class="num">₱{{ number_format($profit['expenses'], 2) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </section>

        <section>
            <h2>{{ __('Utang') }}</h2>
            <table>
                <tbody>
                    <tr>
                        <td>{{ __('Outstanding balance') }}</td>
                        <td class="num">₱{{ number_format($utang['outstanding'], 2) }}</td>
                    </tr>
                    <tr>
                        <td>{{ __('Payments received this period') }}</td>
                        <td class="num">₱{{ number_format($utang['inWindow'], 2) }}</td>
                    </tr>
                </tbody>
            </table>
            <p class="note">{{ __('Outstanding balance covers all branches.') }}</p>
        </section>
    </div>

    <section>
        <h2>{{ __('Dead stock — no sale in 30 days') }}</h2>
        <table>
            <thead>
                <tr>
                    <th>{{ __('Product') }}</th>
                    <th>{{ __('Category') }}</th>
                    <th class="num">{{ __('Stock') }}</th>
                    <th class="num">{{ __('Value at cost') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($deadStock as $p)
                    <tr>
                        <td>{{ $p['name'] }}</td>
                        <td class="muted">{{ $p['category'] }}</td>
                        <td class="num">{{ rtrim(rtrim(number_format($p['quantity'], 2), '0'), '.') }} {{ $p['unit'] }}</td>
                        <td class="num">₱{{ number_format($p['value'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">{{ __('No dead stock.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <footer>
        <span>{{ $business->name }} · {{ $rangeLabel }}</span>
        <span>{{ __('Generated by CashIko') }} · {{ $generatedAt->format('M j, Y g:i A') }}</span>
    </footer>
</div>
</body>
</html>

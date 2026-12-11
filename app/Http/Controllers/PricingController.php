<?php

namespace App\Http\Controllers;

use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Pricing (8.13): plan comparison, billing status and checkout entry. */
class PricingController extends Controller
{
    public function index(Request $request, SubscriptionService $subscriptions)
    {
        $business = $request->user()->business;

        $trialDays = 0;
        if ($business->trial_ends_at) {
            $trialDays = max(0, now()->startOfDay()->diffInDays($business->trial_ends_at, false));
        }

        $summary = $subscriptions->summary($business);

        return Inertia::render('Pricing/Index', [
            'trialDays' => $trialDays,
            'plan' => $business->plan,
            'prices' => config('plans.prices'),
            'currency' => config('plans.currency', 'PHP'),
            'subscription' => $summary['subscription'],
            'scheduledPlan' => $summary['scheduled_plan'],
            'history' => $business->payments()
                ->where('status', 'paid')
                ->take(5)
                ->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'reference' => $p->reference,
                    'plan' => $p->plan,
                    'method' => $p->method,
                    'method_label' => config("plans.methods.{$p->method}.label", ucfirst($p->method)),
                    'amount' => (float) $p->amount,
                    'paid_at' => $p->paid_at?->toDateString(),
                ]),
        ]);
    }

    /**
     * Kept for the legacy button/link name. Paid plans now go through checkout,
     * and a downgrade is scheduled instead of switching immediately.
     */
    public function setPlan(Request $request)
    {
        $data = $request->validate(['plan' => 'required|in:basic,premium']);

        $business = $request->user()->business;

        if ($data['plan'] === 'basic' && $business->plan === 'premium') {
            return redirect()->route('pricing.index')
                ->with('error', __('Downgrades apply at the end of your current cycle.'));
        }

        return redirect()->route('billing.checkout', $data['plan']);
    }
}

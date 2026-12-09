<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Data tools wired to Settings (spec §14 resetData). */
class DataController extends Controller
{
    private const CONFIRM_PHRASE = 'reset my store data';

    public function reset(Request $request)
    {
        $data = $request->validate(['confirm' => 'required|string|max:80']);

        // Typing the phrase is the real gate: a button click is too easy to
        // repeat by accident, and the check is enforced here, not only in Vue.
        if (mb_strtolower(trim($data['confirm'])) !== self::CONFIRM_PHRASE) {
            return back()->with('error', __('Type ":phrase" exactly to reset the store.', ['phrase' => self::CONFIRM_PHRASE]));
        }

        $business = $request->user()->business;

        DB::transaction(function () use ($business) {
            // Staff logins belong to the business; they go with it, otherwise
            // every reset leaves orphan accounts behind.
            \App\Models\User::query()
                ->where('business_id', $business->id)
                ->where('role', 'staff')
                ->delete();

            collect([
                $business->chatMessages(), $business->stockMovements(),
                $business->expenses(), $business->utangEntries(), $business->sales(),
                $business->customers(), $business->products(), $business->expenseCategories(),
                $business->branches(),
            ])->each(fn ($query) => $query->get()->each(fn ($model) => $model->delete()));

            $business->delete();
        });

        return redirect()->to('/')->with('success', __('All data has been reset.'));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\PromoCode;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Developer-only promo code management. */
class SuperadminPromoController extends Controller
{
    public function store(Request $request)
    {
        $data = $this->validated($request);

        PromoCode::query()->create($data);

        return back()->with('success', __('Promo code created.'));
    }

    public function update(Request $request, PromoCode $promo)
    {
        $data = $this->validated($request, $promo);

        $promo->update($data);

        return back()->with('success', __('Promo code updated.'));
    }

    public function toggle(PromoCode $promo)
    {
        $promo->update(['is_active' => ! $promo->is_active]);

        return back()->with('success', $promo->is_active
            ? __('Promo code activated.')
            : __('Promo code deactivated.'));
    }

    public function destroy(PromoCode $promo)
    {
        if ($promo->redemptions_count > 0) {
            return back()->with('error', __('This promo has redemptions. Deactivate it instead of deleting.'));
        }

        $promo->delete();

        return back()->with('success', __('Promo code deleted.'));
    }

    private function validated(Request $request, ?PromoCode $promo = null): array
    {
        $request->merge(['code' => PromoCode::normalize($request->input('code'))]);

        $data = $request->validate([
            'code' => [
                'required', 'string', 'max:40', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('promo_codes', 'code')->ignore($promo?->id),
            ],
            'description' => 'nullable|string|max:160',
            'discount_type' => 'required|in:percent,fixed',
            'discount_value' => 'required|numeric|min:0|max:1000000',
            'trial_days' => 'nullable|integer|min:0|max:365',
            'max_redemptions' => 'nullable|integer|min:1|max:1000000',
            'ends_at' => 'nullable|date',
            'is_active' => 'boolean',
        ]);

        if ($data['discount_type'] === 'percent' && (float) $data['discount_value'] > 100) {
            throw ValidationException::withMessages([
                'discount_value' => __('A percentage discount cannot exceed 100%.'),
            ]);
        }

        $data['trial_days'] = (int) ($data['trial_days'] ?? 0);
        $data['is_active'] = $request->boolean('is_active');
        $data['ends_at'] = ($data['ends_at'] ?? null)
            ? Carbon::parse($data['ends_at'])->endOfDay()
            : null;

        return $data;
    }
}

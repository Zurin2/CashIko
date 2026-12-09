<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Staff accounts (owner only). One login per branch is the demo shape, but the
 * table allows several staff on one branch. Credentials stay visible to the
 * owner so they can hand the login to the cashier; `staff_password` is stored
 * encrypted at rest and never serialized on normal auth payloads.
 */
class StaffController extends Controller
{
    public function index(Request $request)
    {
        $business = $request->user()->business;

        $branches = $business->branches()->orderBy('created_at')->get();
        $staff = $this->staffQuery($business)->with('branch')->orderBy('name')->get();

        return Inertia::render('Staff/Index', [
            'branches' => $branches->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'is_active' => $b->is_active,
            ]),
            'staff' => $staff->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'password' => $u->staff_password,
                'branch_id' => $u->branch_id,
                'branch_name' => $u->branch?->name,
                'branch_is_active' => (bool) $u->branch?->is_active,
                'created_at' => $u->created_at?->toDateString(),
            ]),
        ]);
    }

    public function store(Request $request)
    {
        $business = $request->user()->business;

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => 'required|string|min:6|max:60',
            'branch_id' => 'required|integer',
        ]);

        $branch = $business->branches()->findOrFail($data['branch_id']);
        $plain = data_get($data, 'password');

        User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $plain,
            'staff_password' => $plain,
            'role' => 'staff',
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'email_verified_at' => now(),
        ]);

        return redirect()->to('/staff')->with('success', __('Staff account created.'));
    }

    public function update(Request $request, $staffId)
    {
        $business = $request->user()->business;
        $staff = $this->staffQuery($business)->findOrFail($staffId);

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email,'.$staff->id,
            'password' => 'nullable|string|min:6|max:60',
            'branch_id' => 'required|integer',
        ]);

        $branch = $business->branches()->findOrFail($data['branch_id']);

        $staff->name = $data['name'];
        $staff->email = $data['email'];
        $staff->branch_id = $branch->id;

        $plain = data_get($data, 'password');
        if (! empty($plain)) {
            $staff->forceFill([
                'password' => $plain,
                'staff_password' => $plain,
            ]);
        }

        $staff->save();

        return redirect()->to('/staff')->with('success', __('Staff account updated.'));
    }

    public function destroy(Request $request, $staffId)
    {
        $business = $request->user()->business;
        $staff = $this->staffQuery($business)->findOrFail($staffId);

        $staff->delete();

        return redirect()->to('/staff')->with('success', __('Staff account removed.'));
    }

    /** Staff of this business only — never another tenant's accounts. */
    private function staffQuery($business)
    {
        return User::query()
            ->where('business_id', $business->id)
            ->where('role', 'staff');
    }
}

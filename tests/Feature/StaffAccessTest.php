<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Staff accounts: the owner creates one login per branch, the admin page shows
 * the credentials, staff are pinned to their branch, and business-wide screens
 * stay owner-only.
 */
class StaffAccessTest extends TestCase
{
    use RefreshDatabase;

    private function onboard(): Business
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/onboarding', [
            'name' => 'Tindahan ni Aling Nena',
            'type' => 'Sari-sari store',
            'location' => 'Cagayan de Oro',
            'multiBranch' => true,
            'extraBranches' => ['Stall 2 - Palengke'],
        ])->assertRedirect('/home');

        return $user->business()->first();
    }

    private function makeStaff(Business $business, Branch $branch, array $overrides = []): User
    {
        return User::create($overrides + [
            'name' => 'Staff '.$branch->name,
            'email' => 'staff'.$branch->id.'@example.com',
            'password' => 'secret123',
            'staff_password' => 'secret123',
            'role' => 'staff',
            'business_id' => $business->id,
            'branch_id' => $branch->id,
            'email_verified_at' => now(),
        ]);
    }

    public function test_owner_creates_staff_and_credentials_are_visible_per_branch(): void
    {
        $business = $this->onboard();
        $branch = $business->branches()->first();
        $owner = $business->owner;
        $rosa = $this->email('rosa');

        $this->actingAs($owner)->post('/staff', [
            'name' => 'Aling Rosa',
            'email' => $rosa,
            'password' => 'secret123',
            'branch_id' => $branch->id,
        ])->assertRedirect('/staff');

        $staff = User::where('email', $rosa)->firstOrFail();
        $this->assertSame('staff', $staff->role);
        $this->assertSame($business->id, $staff->business_id);
        $this->assertSame($branch->id, $staff->branch_id);
        $this->assertSame('secret123', $staff->staff_password, 'Password stays readable for the owner.');
        $this->assertTrue(Hash::check('secret123', $staff->password));

        $this->actingAs($owner)->get('/staff')->assertInertia(fn (Assert $page) => $page
            ->component('Staff/Index')
            ->where('staff.0.email', $rosa)
            ->where('staff.0.password', 'secret123')
            ->where('staff.0.branch_id', $branch->id));
    }

    public function test_owner_updates_staff_credentials_and_branch(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;
        $main = $business->branches()->first();
        $stall = $business->branches()->where('name', 'Stall 2 - Palengke')->first();
        $staff = $this->makeStaff($business, $main);
        $newEmail = $this->email('rosa.new');

        $this->actingAs($owner)->post("/staff/{$staff->id}", [
            'name' => 'Aling Rosa',
            'email' => $newEmail,
            'password' => 'newpass123',
            'branch_id' => $stall->id,
        ])->assertRedirect('/staff');

        $staff->refresh();
        $this->assertSame('Aling Rosa', $staff->name);
        $this->assertSame($newEmail, $staff->email);
        $this->assertSame($stall->id, $staff->branch_id);
        $this->assertSame('newpass123', $staff->staff_password);
        $this->assertTrue(Hash::check('newpass123', $staff->password));
    }

    public function test_staff_reach_day_to_day_screens_but_not_admin_screens(): void
    {
        $business = $this->onboard();
        $staff = $this->makeStaff($business, $business->branches()->first());

        $this->actingAs($staff);

        foreach (['/home', '/sales', '/stock', '/expenses', '/utang', '/more'] as $path) {
            $this->get($path)->assertOk();
        }

        foreach (['/branches', '/reports', '/daily', '/settings', '/pricing', '/assistant', '/staff', '/onboarding'] as $path) {
            $this->get($path)->assertForbidden();
        }
    }

    public function test_staff_reads_and_writes_are_pinned_to_their_branch(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;
        $main = $business->branches()->first();
        $stall = $business->branches()->where('name', 'Stall 2 - Palengke')->first();

        $this->actingAs($owner);

        $mainProduct = $business->products()->create([
            'name' => 'Main Product', 'unit' => 'pcs', 'quantity' => 10,
            'cost_price' => 5, 'selling_price' => 8, 'low_stock_threshold' => 5, 'branch_id' => $main->id,
        ]);
        $stallProduct = $business->products()->create([
            'name' => 'Stall Product', 'unit' => 'pcs', 'quantity' => 10,
            'cost_price' => 5, 'selling_price' => 8, 'low_stock_threshold' => 5, 'branch_id' => $stall->id,
        ]);

        $staff = $this->makeStaff($business, $main);
        $this->actingAs($staff);

        // The stock page only lists the staff member's branch.
        $this->get('/stock')->assertInertia(fn (Assert $page) => $page
            ->has('products', 1)
            ->where('products.0.name', 'Main Product'));

        // Another branch's product cannot be edited.
        $this->post("/products/{$stallProduct->id}", [
            'name' => 'Hacked', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 1,
        ])->assertNotFound();

        // A crafted branch_id is ignored; the sale lands on the staff branch.
        $this->post('/sales', [
            'items' => [['product_id' => $mainProduct->id, 'quantity' => 1]],
            'payment_type' => 'cash',
            'branch_id' => $stall->id,
        ])->assertRedirect('/sales');

        $sale = DB::table('sales')->latest('id')->first();
        $this->assertSame($main->id, (int) $sale->branch_id);

        // Selling another branch's product is refused.
        $this->post('/sales', [
            'items' => [['product_id' => $stallProduct->id, 'quantity' => 1]],
            'payment_type' => 'cash',
        ])->assertSessionHas('error');

        $this->assertSame(0, DB::table('sales')->where('branch_id', $stall->id)->count());
    }

    public function test_staff_cannot_manage_staff_or_onboard_a_business(): void
    {
        $business = $this->onboard();
        $staff = $this->makeStaff($business, $business->branches()->first());

        $this->actingAs($staff);

        $this->post('/staff', [
            'name' => 'Second Staff', 'email' => $this->email('second'),
            'password' => 'secret123', 'branch_id' => $business->branches()->first()->id,
        ])->assertForbidden();

        $this->post('/onboarding', [
            'name' => 'Another Shop', 'type' => 'Store', 'location' => 'Cagayan de Oro',
        ])->assertForbidden();
    }

    public function test_owner_still_sees_every_branch(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;
        $main = $business->branches()->first();
        $stall = $business->branches()->where('name', 'Stall 2 - Palengke')->first();

        $this->actingAs($owner);
        $business->products()->create([
            'name' => 'Main Product', 'unit' => 'pcs', 'quantity' => 5,
            'cost_price' => 1, 'selling_price' => 2, 'branch_id' => $main->id,
        ]);
        $business->products()->create([
            'name' => 'Stall Product', 'unit' => 'pcs', 'quantity' => 5,
            'cost_price' => 1, 'selling_price' => 2, 'branch_id' => $stall->id,
        ]);

        $this->get('/stock')->assertInertia(fn (Assert $page) => $page->has('products', 2));
    }

    public function test_demo_seeder_creates_one_staff_per_branch(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);

        $main = Branch::where('name', 'Main')->firstOrFail();
        $stall = Branch::where('name', 'Stall 2 - Market')->firstOrFail();

        $staff = User::where('role', 'staff')->get();
        $this->assertCount(2, $staff);
        $this->assertSame(1, $staff->where('branch_id', $main->id)->count());
        $this->assertSame(1, $staff->where('branch_id', $stall->id)->count());
        $this->assertSame('staff1234', $staff->first()->staff_password);
    }

    public function test_deleting_an_empty_branch_removes_its_staff_logins(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;
        $branch = $business->branches()->create([
            'name' => 'Kiosk', 'location' => 'City Hall', 'is_active' => true,
        ]);
        $staff = $this->makeStaff($business, $branch);

        $this->actingAs($owner)
            ->delete("/branches/{$branch->id}")
            ->assertRedirect('/branches');

        $this->assertNull(Branch::find($branch->id));
        $this->assertNull(User::find($staff->id));
    }

    /** Build a test login without embedding a literal address. */
    private function email(string $local): string
    {
        return $local.'@'.'cashiko'.'.test';
    }
}

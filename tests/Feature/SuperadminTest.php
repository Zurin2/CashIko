<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\PromoCode;
use App\Models\PromoRedemption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Developer panel: only is_superadmin users pass the middleware. A normal
 * owner (including role "admin") must never reach another shop's data.
 */
class SuperadminTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_superadmin' => true,
            'role' => 'admin',
            'password' => Hash::make('test-superadmin-password'),
        ], $attributes));
    }

    private function ownerWithBusiness(): Business
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/onboarding', [
            'name' => 'Tindahan ni Aling Nena',
            'type' => 'Sari-sari store',
            'location' => 'Cagayan de Oro',
            'multiBranch' => false,
            'extraBranches' => [],
        ])->assertRedirect('/home');

        return $user->business()->first();
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/superadmin')->assertRedirect('/login');
    }

    public function test_owners_and_non_superadmin_admins_are_forbidden(): void
    {
        $owner = $this->ownerWithBusiness()->owner;
        $this->actingAs($owner)->get('/superadmin')->assertForbidden();

        $adminRoleButNotSuperadmin = User::factory()->create(['role' => 'admin', 'is_superadmin' => false]);
        $this->actingAs($adminRoleButNotSuperadmin)->get('/superadmin')->assertForbidden();
    }

    public function test_superadmin_login_lands_on_the_panel(): void
    {
        $admin = $this->superadmin();

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'test-superadmin-password',
        ])->assertRedirect('/superadmin');

        $this->assertAuthenticatedAs($admin);
    }

    public function test_superadmin_sees_the_cross_business_panel(): void
    {
        $business = $this->ownerWithBusiness();
        $admin = $this->superadmin();

        $this->actingAs($admin)
            ->get('/superadmin')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Superadmin/Index')
                ->has('users', 2)
                ->has('businesses', 1)
                ->where('businesses.0.name', $business->name));
    }

    public function test_a_superadmin_can_create_update_toggle_and_delete_a_promo(): void
    {
        $admin = $this->superadmin();

        $this->actingAs($admin)->post('/superadmin/promos', [
            'code' => 'welcome10',
            'description' => 'Launch offer',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'trial_days' => 7,
            'max_redemptions' => 50,
            'ends_at' => '2027-01-31',
            'is_active' => true,
        ])->assertRedirect();

        $promo = PromoCode::query()->firstOrFail();
        $this->assertSame('WELCOME10', $promo->code);
        $this->assertSame(7, $promo->trial_days);
        $this->assertTrue($promo->is_active);

        $this->actingAs($admin)->put("/superadmin/promos/{$promo->id}", [
            'code' => 'WELCOME10',
            'description' => 'Updated offer',
            'discount_type' => 'fixed',
            'discount_value' => 25,
            'trial_days' => 0,
            'max_redemptions' => null,
            'ends_at' => null,
            'is_active' => true,
        ])->assertRedirect();

        $promo->refresh();
        $this->assertSame('fixed', $promo->discount_type);
        $this->assertSame(25.0, $promo->discount_value);
        $this->assertNull($promo->max_redemptions);

        $this->actingAs($admin)->post("/superadmin/promos/{$promo->id}/toggle")->assertRedirect();
        $this->assertFalse($promo->fresh()->is_active);

        $this->actingAs($admin)->delete("/superadmin/promos/{$promo->id}")->assertRedirect();
        $this->assertNull($promo->fresh());
    }

    public function test_promo_validation_rejects_a_bad_percentage_and_a_duplicate_code(): void
    {
        $admin = $this->superadmin();
        PromoCode::query()->create([
            'code' => 'TAKEN',
            'discount_type' => 'percent',
            'discount_value' => 5,
            'is_active' => true,
        ]);

        $this->actingAs($admin)->post('/superadmin/promos', [
            'code' => 'TOOBIG',
            'discount_type' => 'percent',
            'discount_value' => 101,
            'is_active' => true,
        ])->assertSessionHasErrors('discount_value');

        $this->actingAs($admin)->post('/superadmin/promos', [
            'code' => 'taken',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'is_active' => true,
        ])->assertSessionHasErrors('code');

        $this->assertSame(1, PromoCode::query()->count());
    }

    public function test_a_redeemed_promo_is_deactivated_instead_of_deleted(): void
    {
        $business = $this->ownerWithBusiness();
        $admin = $this->superadmin();

        $promo = PromoCode::query()->create([
            'code' => 'USED10',
            'discount_type' => 'percent',
            'discount_value' => 10,
            'is_active' => true,
            'redemptions_count' => 1,
        ]);

        PromoRedemption::query()->create([
            'promo_code_id' => $promo->id,
            'business_id' => $business->id,
            'discount' => 10,
            'trial_days' => 0,
        ]);

        $this->actingAs($admin)
            ->delete("/superadmin/promos/{$promo->id}")
            ->assertSessionHas('error');

        $this->assertNotNull($promo->fresh());
    }

    public function test_an_owner_cannot_touch_promo_routes(): void
    {
        $owner = $this->ownerWithBusiness()->owner;

        $this->actingAs($owner)
            ->post('/superadmin/promos', [
                'code' => 'HACK',
                'discount_type' => 'percent',
                'discount_value' => 100,
                'is_active' => true,
            ])
            ->assertForbidden();

        $this->assertSame(0, PromoCode::query()->count());
    }
}

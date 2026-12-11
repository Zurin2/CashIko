<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Routes that the original flow suite never touched: expenses, reports + CSV,
 * daily, plans, reset, product CRUD, tags, assistant, branches, superadmin
 * and photos. One test per route group, same fixtures as CashIkoFlowTest.
 */
class CashIkoCoverageTest extends TestCase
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

    public function test_expenses_page_and_crud(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/expenses')->assertOk();

        $this->post('/expenses', [
            'amount' => 150,
            'category' => 'Utilities',
            'date' => now()->toDateString(),
            'note' => 'Kuryente',
        ])->assertRedirect('/expenses');

        $expense = $business->expenses()->first();
        $this->assertNotNull($expense);
        $this->assertSame('Utilities', $expense->category);
        $this->assertNotNull($expense->branch_id, 'Expense falls back to the first active branch.');

        $this->delete("/expenses/{$expense->id}")->assertRedirect('/expenses');
        $this->assertDatabaseMissing('expenses', ['id' => $expense->id]);
    }

    public function test_reports_page_and_csv_export(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $business->sales()->create([
            'branch_id' => $business->branches()->first()->id,
            'date_time' => now(),
            'payment_type' => 'cash',
            'total' => 56,
            'total_cost' => 40,
            'status' => 'active',
            'items' => [['product_id' => 1, 'name' => 'Sabon Bar', 'quantity' => 2, 'unit_price' => 28, 'unit_cost' => 20]],
        ]);

        $this->actingAs($owner)->get('/reports')->assertOk();

        $csv = $this->get('/reports/csv?range=month');
        $csv->assertOk();
        $this->assertStringContainsString('Date,Items,Payment,Total,Cost', $csv->streamedContent());
    }

    public function test_daily_summary_page_renders(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)->get('/daily')->assertOk();
    }

    public function test_plan_switch_enters_checkout_instead_of_changing_plan_directly(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/pricing')->assertOk();

        $this->post('/pricing', ['plan' => 'premium'])->assertRedirect('/billing/checkout/premium');
        $this->assertSame('basic', $business->fresh()->plan);

        $this->post('/pricing', ['plan' => 'free'])->assertSessionHasErrors('plan');
    }

    public function test_reset_all_data_removes_the_business(): void
    {
        $business = $this->onboard();

        // A wrong phrase does nothing at all.
        $this->actingAs($business->owner)->post('/data/reset', ['confirm' => 'reset'])->assertSessionHas('error');
        $this->assertDatabaseHas('businesses', ['id' => $business->id]);

        $this->actingAs($business->owner)->post('/data/reset', ['confirm' => 'reset my store data'])->assertRedirect('/');

        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_product_create_update_and_delete(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;
        $branch = $business->branches()->first();

        $this->actingAs($owner)->post('/products', [
            'name' => 'Milo Sachet',
            'category' => 'Drinks',
            'unit' => 'sachet',
            'quantity' => 12,
            'cost_price' => 8,
            'selling_price' => 12,
            'branch_id' => $branch->id,
        ])->assertRedirect('/stock');

        $product = $business->products()->where('name', 'Milo Sachet')->firstOrFail();
        $this->assertSame(12.0, (float) $product->quantity);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $product->id, 'type' => 'restock']);

        $this->post("/products/{$product->id}", [
            'name' => 'Milo 22g',
            'unit' => 'sachet',
            'cost_price' => 8,
            'selling_price' => 13,
            'branch_id' => $branch->id,
        ])->assertRedirect('/stock');
        $this->assertSame('Milo 22g', $product->fresh()->name);

        $this->delete("/products/{$product->id}")->assertRedirect('/stock');
        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_customer_can_be_tagged_trusted_or_watch(): void
    {
        $business = $this->onboard();
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Mang Tonyo']);

        $this->actingAs($business->owner)
            ->from('/utang')
            ->post("/customers/{$customer->id}/tag", ['tag' => 'trusted'])
            ->assertRedirect('/utang');
        $this->assertSame('trusted', $customer->fresh()->tag);

        $this->post("/customers/{$customer->id}/tag", ['tag' => 'vip'])->assertSessionHasErrors('tag');
    }

    public function test_assistant_requires_premium_and_saves_the_exchange(): void
    {
        config(['services.gemini.key' => null, 'services.assistant.url' => null, 'services.assistant.key' => null]);
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/assistant')->assertRedirect('/pricing');

        $business->update(['plan' => 'premium']);
        // The guard's user instance caches its business relation across requests.
        $owner->unsetRelation('business');
        $this->get('/assistant')->assertOk();

        $this->post('/assistant/ask', ['question' => 'How much profit did I make?'])->assertRedirect('/assistant');
        $this->assertSame(2, $business->chatMessages()->count());
    }

    public function test_branch_create_and_update_are_premium_only(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)
            ->post('/branches', ['name' => 'Stall 3'])
            ->assertRedirect('/branches')
            ->assertSessionHas('error');

        $business->update(['plan' => 'premium']);
        // The guard's user instance caches its business relation across requests.
        $owner->unsetRelation('business');

        $this->post('/branches', ['name' => 'Stall 3', 'city' => 'Cagayan de Oro'])
            ->assertRedirect('/branches');
        $branch = $business->branches()->where('name', 'Stall 3')->firstOrFail();
        $this->assertSame('Cagayan de Oro', $branch->city);

        $this->post("/branches/{$branch->id}", ['name' => 'Stall 3 - Market'])
            ->assertRedirect('/branches');
        $this->assertSame('Stall 3 - Market', $branch->fresh()->name);
    }

    public function test_onboarding_page_renders_for_a_user_without_business(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/onboarding')->assertOk();
    }

    public function test_superadmin_page_is_gated(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner);
        $this->assertFalse(Gate::allows('view-superadmin', $owner));
        $this->get('/superadmin')->assertOk();

        $owner->update(['is_superadmin' => true]);
        $this->assertTrue(Gate::allows('view-superadmin', $owner->fresh()));
        $this->get('/superadmin')->assertOk();
    }

    public function test_product_photo_uploads_and_is_served_by_signed_url(): void
    {
        $business = $this->onboard();
        Storage::fake('private');

        $response = $this->actingAs($business->owner)
            ->post('/photos', ['photo' => File::image('product.png', 40, 40)])
            ->assertOk();

        $path = $response->json('photo_path');
        $this->assertNotEmpty($path);
        Storage::disk('private')->assertExists($path);

        $url = URL::temporarySignedRoute('photo.view', now()->addMinutes(5), ['path' => $path]);
        $this->get($url)->assertOk();
    }

    public function test_demo_seeder_builds_a_presentable_shop(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);

        $this->assertSame(1, Business::count());
        $this->assertGreaterThanOrEqual(8, \App\Models\Product::count());
        $this->assertGreaterThanOrEqual(10, Sale::count());
        $this->assertGreaterThanOrEqual(1, Expense::count());
        $this->assertGreaterThanOrEqual(1, Customer::count());
    }
}

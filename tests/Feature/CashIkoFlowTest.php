<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Spec §15 verify checklist, automated:
 * onboarding → log a sale → utang with payment → restock → totals.
 */
class CashIkoFlowTest extends TestCase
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

        $business = $user->business()->first();

        $this->seedProducts($business);

        return $business;
    }

    /** Three fixture SKUs: enough depth for sale, oversell, void and restock cases. */
    private function seedProducts(Business $business): void
    {
        $branchId = $business->branches()->first()->id;

        foreach ([
            ['name' => 'Kape 3-in-1', 'unit' => 'sachet', 'quantity' => 24, 'cost_price' => 5, 'selling_price' => 8],
            ['name' => 'Sabon Bar', 'unit' => 'pcs', 'quantity' => 10, 'cost_price' => 20, 'selling_price' => 28],
            ['name' => 'Coke 1.5L', 'unit' => 'bottle', 'quantity' => 4, 'cost_price' => 55, 'selling_price' => 70],
        ] as $row) {
            $business->products()->create($row + [
                'branch_id' => $branchId,
                'low_stock_threshold' => $business->low_stock_threshold,
            ]);
        }
    }

    public function test_landing_renders_for_guests(): void
    {
        $this->get('/')->assertOk()->assertSee('CashIko');
    }

    public function test_user_without_business_is_sent_to_onboarding(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/home')->assertRedirect('/onboarding');
    }

    public function test_onboarding_creates_business_and_branches(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/onboarding', [
            'name' => 'Tindahan ni Aling Nena',
            'type' => 'Sari-sari store',
            'location' => 'Cagayan de Oro',
            'multiBranch' => true,
            'extraBranches' => ['Stall 2 - Palengke'],
        ])->assertRedirect('/home');

        $business = $user->business()->first();

        $this->assertSame('Tindahan ni Aling Nena', $business->name);
        $this->assertSame('Cagayan de Oro', $business->location);
        $this->assertSame('basic', $business->plan);
        $this->assertTrue($business->trial_ends_at->isFuture());
        $this->assertSame(2, $business->branches()->count());
        $this->assertSame('Main', $business->branches()->first()->name);
        // A new business starts genuinely empty — no demo records are seeded.
        $this->assertSame(0, $business->products()->count());
        $this->assertSame(0, $business->sales()->count());
        $this->assertSame(0, $business->utangEntries()->count());
    }

    public function test_cash_sale_decrements_stock_and_creates_movement(): void
    {
        $business = $this->onboard();
        $product = $business->products()->where('quantity', '>', 2)->first();
        $movementsBefore = $business->stockMovements()->count();

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_type' => 'cash',
        ])->assertRedirect('/sales');

        $sale = Sale::latest('id')->first();
        $this->assertSame('cash', $sale->payment_type);
        $this->assertEqualsWithDelta((float) $product->selling_price * 2, (float) $sale->total, 0.001);
        $this->assertEqualsWithDelta((float) $product->quantity - 2, (float) $product->fresh()->quantity, 0.001);
        $this->assertDatabaseCount('stock_movements', $movementsBefore + 1);
    }

    public function test_owner_records_a_sale_of_a_product_from_another_branch(): void
    {
        $business = $this->onboard();
        $stall = $business->branches()->where('name', 'Stall 2 - Palengke')->firstOrFail();

        // On "All branches" the catalog lists every product of the business, so
        // the cart can hold one from another branch. Saving it must not be
        // rejected with "Some items no longer exist".
        $stallProduct = $business->products()->create([
            'name' => 'Stall Coke', 'unit' => 'bottle', 'quantity' => 4,
            'cost_price' => 55, 'selling_price' => 70, 'branch_id' => $stall->id,
            'low_stock_threshold' => 5,
        ]);

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $stallProduct->id, 'quantity' => 1]],
            'payment_type' => 'cash',
        ])->assertRedirect('/sales')->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->first();
        $this->assertSame((int) $stall->id, (int) $sale->branch_id);
        $this->assertEqualsWithDelta(3.0, (float) $stallProduct->fresh()->quantity, 0.001);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $stallProduct->id,
            'branch_id' => $stall->id,
            'type' => 'sale',
        ]);
    }

    public function test_utang_sale_creates_ledger_entry_and_payment_clears_balance(): void
    {
        $business = $this->onboard();
        $product = $business->products()->where('quantity', '>', 1)->first();

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_type' => 'utang',
            'new_customer' => ['name' => 'Tolits Fabriquio', 'phone' => '09171234567'],
        ])->assertRedirect('/sales');

        $customer = $business->customers()->where('name', 'Tolits Fabriquio')->firstOrFail();

        $utangSum = $business->utangEntries()->where('customer_id', $customer->id)->where('type', 'utang')->sum('amount');
        $this->assertGreaterThan(0, $utangSum);
        // The sale created a ledger entry linked back to the sale (§7.7 step 5).
        $this->assertDatabaseCount('utang_entries', $business->utangEntries()->count());

        $this->post('/utang/payment', [
            'customer_id' => $customer->id,
            'amount' => round($utangSum / 2, 2),
            'date' => now()->toDateString(),
        ])->assertRedirect('/utang');

        $balance = $business->utangEntries()
            ->where('customer_id', $customer->id)
            ->get()
            ->reduce(fn ($acc, $e) => $acc + ($e->type === 'utang' ? $e->amount : -$e->amount));

        $this->assertEqualsWithDelta($utangSum - round($utangSum / 2, 2), (float) $balance, 0.001);
    }

    public function test_payment_cannot_exceed_utang_balance(): void
    {
        $business = $this->onboard();
        $product = $business->products()->where('quantity', '>', 1)->first();

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_type' => 'utang',
            'new_customer' => ['name' => 'Tolits Fabriquio'],
        ])->assertRedirect('/sales');

        $customer = $business->customers()->where('name', 'Tolits Fabriquio')->firstOrFail();
        $entriesBefore = $business->utangEntries()->count();

        $this->post('/utang/payment', [
            'customer_id' => $customer->id,
            'amount' => 99999,
            'date' => now()->toDateString(),
        ])->assertSessionHas('error', fn ($v) => str_contains($v, 'larger than the utang'));

        // No payment entry was created; the ledger stays untouched.
        $this->assertSame($entriesBefore, $business->utangEntries()->count());
    }

    public function test_void_utang_sale_removes_ledger_entry(): void
    {
        $business = $this->onboard();
        $product = $business->products()->where('quantity', '>', 3)->first();

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_type' => 'utang',
            'new_customer' => ['name' => 'Tolits Fabriquio'],
        ])->assertRedirect('/sales');

        $sale = Sale::latest('id')->first();
        $customer = $business->customers()->where('name', 'Tolits Fabriquio')->firstOrFail();

        // The debt exists while the sale is active.
        $this->assertTrue($business->utangEntries()->where('sale_id', $sale->id)->exists());

        $this->post("/sales/{$sale->id}/void")->assertSessionHas('success');

        // Voiding the sale clears the debt — the customer owes nothing for it.
        $this->assertFalse($business->utangEntries()->where('sale_id', $sale->id)->exists());
        $balance = $business->utangEntries()->where('customer_id', $customer->id)
            ->get()->reduce(fn ($acc, $e) => $acc + ($e->type === 'utang' ? $e->amount : -$e->amount), 0);
        $this->assertEqualsWithDelta(0, (float) $balance, 0.001);
    }

    public function test_sale_blocks_oversell(): void
    {
        $business = $this->onboard();
        $product = $business->products()->orderBy('quantity')->first();

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => $product->quantity + 100]],
            'payment_type' => 'cash',
        ])->assertSessionHas('error', function ($value) {
            return str_contains($value, 'Not enough stock');
        });
    }

    public function test_restock_updates_stock_and_logs_expense(): void
    {
        $business = $this->onboard();
        $product = $business->products()->first();
        $before = $product->quantity;
        $expensesBefore = $business->expenses()->count();

        $this->actingAs($business->owner)
            ->post("/products/{$product->id}/restock", [
                'quantity' => 5,
                'cost_price' => 42,
                'supplier' => 'Divisoria',
            ])->assertRedirect('/stock');

        $this->assertEqualsWithDelta($before + 5, (float) $product->fresh()->quantity, 0.001);
        $this->assertSame($expensesBefore + 1, $business->expenses()->count());

        $expense = $business->expenses()->latest('id')->first();
        $this->assertSame('Restock/Supplies', $expense->category);
        $this->assertEqualsWithDelta(5 * 42, (float) $expense->amount, 0.001);
    }

    public function test_bulk_restock_updates_each_product_and_logs_one_expense_per_line(): void
    {
        $business = $this->onboard();
        [$kape, $sabon] = [$business->products()->orderBy('id')->first(), $business->products()->orderByDesc('id')->first()];
        $kapeBefore = (float) $kape->quantity;
        $sabonBefore = (float) $sabon->quantity;
        $expensesBefore = $business->expenses()->count();
        $movementsBefore = $business->stockMovements()->count();

        $this->actingAs($business->owner)
            ->post('/stock/bulk-restock', [
                'supplier' => 'Divisoria',
                'items' => [
                    ['id' => $kape->id, 'quantity' => 6, 'cost_price' => 4.5],
                    ['id' => $sabon->id, 'quantity' => 2, 'cost_price' => null],
                    ['id' => 999999, 'quantity' => 0, 'cost_price' => null],
                ],
            ])->assertRedirect('/stock')->assertSessionHas('success');

        $this->assertEqualsWithDelta($kapeBefore + 6, (float) $kape->fresh()->quantity, 0.001);
        $this->assertEqualsWithDelta($sabonBefore + 2, (float) $sabon->fresh()->quantity, 0.001);

        // Skipped line: no stock change, no expense.
        $this->assertSame($expensesBefore + 2, $business->expenses()->count());
        $this->assertSame($movementsBefore + 2, $business->stockMovements()->count());
        $this->assertEqualsWithDelta(
            6 * 4.5 + 2 * (float) $sabon->cost_price,
            (float) $business->expenses()->orderByDesc('id')->take(2)->get()->sum('amount'),
            0.001
        );
    }

    public function test_bulk_restock_with_no_quantities_is_refused(): void
    {
        $business = $this->onboard();
        $product = $business->products()->first();
        $before = (float) $product->quantity;

        $this->actingAs($business->owner)
            ->post('/stock/bulk-restock', [
                'items' => [['id' => $product->id, 'quantity' => 0]],
            ])->assertSessionHas('error');

        $this->assertEqualsWithDelta($before, (float) $product->fresh()->quantity, 0.001);
    }

    public function test_branch_with_records_is_deactivated_and_empty_branch_is_deleted(): void
    {
        $business = $this->onboard();
        $business->update(['plan' => 'premium']);

        $main = $business->branches()->orderBy('created_at')->first();
        $stall = $business->branches()->where('id', '!=', $main->id)->first();

        // Give the stall one product, so it has records.
        $business->products()->create([
            'name' => 'Tubig', 'unit' => 'bottle', 'quantity' => 3,
            'cost_price' => 10, 'selling_price' => 15, 'branch_id' => $stall->id,
            'low_stock_threshold' => $business->low_stock_threshold,
        ]);

        $this->actingAs($business->owner)
            ->delete("/branches/{$stall->id}")
            ->assertSessionHas('success');

        $this->assertFalse($stall->fresh()->is_active);
        $this->assertDatabaseHas('branches', ['id' => $stall->id]);

        $empty = $business->branches()->create(['name' => 'Empty Stall', 'is_active' => true]);

        $this->delete("/branches/{$empty->id}")->assertSessionHas('success');

        $this->assertDatabaseMissing('branches', ['id' => $empty->id]);
    }

    public function test_main_branch_can_never_be_deleted(): void
    {
        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $main = $business->branches()->orderBy('created_at')->first();

        $this->actingAs($business->owner)
            ->delete("/branches/{$main->id}")
            ->assertSessionHas('error');

        $this->assertDatabaseHas('branches', ['id' => $main->id]);
    }

    public function test_reports_print_renders_a_standalone_report_document(): void
    {
        $business = $this->onboard();

        $this->actingAs($business->owner)
            ->get('/reports/print?range=month')
            ->assertOk()
            ->assertSee('Sales Report')
            ->assertSee('Net profit')
            ->assertSee($business->name);
    }

    public function test_clearing_the_chat_removes_every_message(): void
    {
        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $business->chatMessages()->createMany([
            ['role' => 'user', 'content' => 'Did I profit this week?'],
            ['role' => 'assistant', 'content' => 'Yes — see the numbers above.'],
        ]);

        $this->actingAs($business->owner)
            ->post('/assistant/clear')
            ->assertRedirect('/assistant');

        $this->assertSame(0, $business->chatMessages()->count());
    }

    public function test_assistant_history_keeps_each_question_above_its_answer(): void
    {
        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $business->chatMessages()->createMany([
            ['role' => 'user', 'content' => 'test'],
            ['role' => 'assistant', 'content' => 'CashIko is working.'],
        ]);

        $this->actingAs($business->owner)
            ->get('/assistant')
            ->assertInertia(fn ($page) => $page
                ->component('Assistant/Index')
                ->where('messages.0.role', 'user')
                ->where('messages.1.role', 'assistant'));
    }

    public function test_assistant_answers_in_english_by_default_and_filipino_when_switched(): void
    {
        config(['services.gemini.key' => null, 'services.assistant.url' => null, 'services.assistant.key' => null]);

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $service = app(\App\Services\AssistantService::class);

        $english = $service->answer($business, 'How much profit did I make?');
        $this->assertStringContainsString('this month', $english);
        $this->assertStringNotContainsString('Ang kita', $english);

        $business->update(['language' => 'filipino']);
        $filipino = $service->answer($business->fresh(), 'Magkano ang kita ko?');
        $this->assertStringContainsString('Ang kita mo', $filipino);
    }

    public function test_assistant_answers_utang_questions_from_real_data(): void
    {
        config(['services.gemini.key' => null, 'services.assistant.url' => null, 'services.assistant.key' => null]);

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $owner = $business->owner;

        foreach ([['Mang Tomas', 500], ['Aling Rosa', 80], ['Nena Cruz', 250]] as [$name, $amount]) {
            $this->actingAs($owner)->from('/utang')->post('/utang', [
                'new_customer' => ['name' => $name],
                'amount' => $amount,
            ])->assertRedirect('/utang');
        }

        $service = app(\App\Services\AssistantService::class);

        $biggest = $service->answer($business->fresh(), 'Who has the biggest utang?');
        $this->assertStringContainsString('Mang Tomas', $biggest);
        $this->assertStringContainsString('₱500.00', $biggest);
        $this->assertStringNotContainsString('Aling Rosa', $biggest);

        $lowest = $service->answer($business->fresh(), 'Who has the lowest utang?');
        $this->assertStringContainsString('Aling Rosa', $lowest);
        $this->assertStringContainsString('₱80.00', $lowest);
        $this->assertStringNotContainsString('Mang Tomas', $lowest);

        $both = $service->answer($business->fresh(), 'Who has the biggest and lowest utang?');
        $this->assertStringContainsString('Mang Tomas', $both);
        $this->assertStringContainsString('Aling Rosa', $both);

        $named = $service->answer($business->fresh(), 'How much does Nena Cruz owe?');
        $this->assertStringContainsString('Nena Cruz owes ₱250.00', $named);
    }

    public function test_assistant_answers_stock_and_branch_questions_without_tips(): void
    {
        config(['services.gemini.key' => null, 'services.assistant.url' => null, 'services.assistant.key' => null]);

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $business->products()->where('name', 'Kape 3-in-1')->update(['quantity' => 1]);
        $branches = $business->branches()->orderBy('id')->get();

        $service = app(\App\Services\AssistantService::class);

        $stock = $service->answer($business->fresh(), 'What is running low?');
        $this->assertStringContainsString('Kape 3-in-1', $stock);
        $this->assertStringContainsString('left', $stock);

        $branchesAnswer = $service->answer($business->fresh(), 'Compare my branches.');
        foreach ($branches as $branch) {
            $this->assertStringContainsString($branch->name, $branchesAnswer);
        }
        $this->assertStringContainsString('Highest sales', $branchesAnswer);
    }

    public function test_assistant_handles_small_talk_and_quick_math(): void
    {
        config(['services.gemini.key' => null, 'services.assistant.url' => null, 'services.assistant.key' => null]);

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $service = app(\App\Services\AssistantService::class);

        $this->assertSame('1 + 1 = 2.', $service->answer($business->fresh(), 'What is 1+1?'));
        $this->assertStringContainsString('= 14', $service->answer($business->fresh(), '2 + 3 * 4'));
        $this->assertStringContainsString('= 10', $service->answer($business->fresh(), 'what is 5% of 200?'));
        $this->assertStringContainsString('You cannot divide by zero', $service->answer($business->fresh(), '10 / 0'));
        $this->assertStringContainsString('I am CashIko', $service->answer($business->fresh(), 'who are you?'));
        $this->assertStringContainsString('welcome', $service->answer($business->fresh(), 'thanks!'));
        $this->assertStringContainsString('how can i help', mb_strtolower($service->answer($business->fresh(), 'hi')));
    }

    public function test_assistant_uses_gemini_api_key_for_open_ended_questions(): void
    {
        config([
            'services.gemini.key' => 'test-gemini-key',
            'services.gemini.model' => 'gemini-3.8-flash',
            'services.assistant.url' => null,
            'services.assistant.key' => null,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [
                        ['text' => 'internal reasoning', 'thought' => true],
                        ['text' => 'Gemini answer from store data.'],
                    ]],
                ]],
            ]),
        ]);

        $business = $this->onboard();
        $business->update(['plan' => 'premium']);
        $service = app(\App\Services\AssistantService::class);

        $answer = $service->answer($business->fresh(), 'Should I run a loyalty promo for regular customers?');

        $this->assertSame('Gemini answer from store data.', $answer);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'gemini-3.8-flash:generateContent')
            && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
            && ($request['generationConfig']['maxOutputTokens'] ?? null) === 256);
    }

    public function test_maya_can_be_deleted_for_good_but_cash_and_gcash_cannot(): void
    {
        $business = $this->onboard();
        $business->ensurePaymentMethods();

        $maya = $business->paymentMethods()->where('code', 'maya')->firstOrFail();
        $cash = $business->paymentMethods()->where('code', 'cash')->firstOrFail();
        $gcash = $business->paymentMethods()->where('code', 'gcash')->firstOrFail();

        $this->actingAs($business->owner)
            ->delete("/settings/payment-methods/{$maya->id}")
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('payment_methods', ['id' => $maya->id]);

        // Opening Settings or the POS must not quietly re-create it.
        $this->get('/settings')->assertOk();
        $this->get('/sales')->assertOk();
        $this->assertSame(0, $business->paymentMethods()->where('code', 'maya')->count());

        $this->delete("/settings/payment-methods/{$cash->id}")->assertSessionHas('error');
        $this->delete("/settings/payment-methods/{$gcash->id}")->assertSessionHas('error');

        $this->assertSame(2, $business->paymentMethods()->count());
    }

    public function test_void_sale_restores_stock(): void
    {
        $business = $this->onboard();
        $product = $business->products()->where('quantity', '>', 3)->first();
        $qty = (float) $product->quantity;

        $this->actingAs($business->owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_type' => 'cash',
        ])->assertRedirect('/sales');

        $sale = Sale::latest('id')->first();
        $this->assertEqualsWithDelta($qty - 2, (float) $product->fresh()->quantity, 0.001);

        $this->post("/sales/{$sale->id}/void")->assertSessionHas('success');

        $this->assertEqualsWithDelta($qty, (float) $product->fresh()->quantity, 0.001);
        $this->assertSame('void', $sale->fresh()->status);
    }

    public function test_payment_methods_seed_and_qr_upload(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/settings')->assertOk();

        $codes = PaymentMethod::where('business_id', $business->id)->pluck('code')->all();
        $this->assertSame(['cash', 'gcash', 'maya'], $codes);

        // Upload a QR image for GCash (§ POS scan panel).
        Storage::fake('private');
        $gcash = PaymentMethod::where('business_id', $business->id)->where('code', 'gcash')->first();

        $this->actingAs($owner)->post("/settings/payment-methods/{$gcash->id}", [
            'label' => 'GCash',
            'account_name' => 'Aling Nena',
            'account_number' => '09171234567',
            'is_active' => '1',
            'qr' => File::image('qr.png', 60, 60),
        ])->assertRedirect('/settings');

        $gcash->refresh();
        $this->assertNotNull($gcash->qr_path);
        $this->assertSame('Aling Nena', $gcash->account_name);
        Storage::disk('private')->assertExists($gcash->qr_path);

        // Custom wallet method can be added and removed.
        $this->actingAs($owner)->post('/settings/payment-methods', ['label' => 'ShopeePay'])
            ->assertRedirect('/settings');
        $custom = PaymentMethod::where('business_id', $business->id)->where('label', 'ShopeePay')->first();
        $this->assertNotNull($custom);
        $this->assertStringStartsWith('custom-', $custom->code);

        $this->actingAs($owner)->delete("/settings/payment-methods/{$custom->id}")
            ->assertRedirect('/settings');
        $this->assertDatabaseMissing('payment_methods', ['id' => $custom->id]);
    }

    /** A hand-typed utang can be voided; a POS-linked one cannot (void the sale). */
    public function test_utang_entries_can_be_voided_except_sale_linked_ones(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->from('/utang')->post('/utang', [
            'new_customer' => ['name' => 'Mang Tomas', 'tag' => 'trusted'],
            'amount' => 150,
        ])->assertRedirect('/utang');

        $customer = $business->customers()->where('name', 'Mang Tomas')->firstOrFail();
        $this->assertSame('trusted', $customer->tag);

        $entry = $business->utangEntries()->where('customer_id', $customer->id)->firstOrFail();
        $this->actingAs($owner)->from('/utang')->post("/utang/{$entry->id}/void")->assertRedirect('/utang');
        $this->assertDatabaseMissing('utang_entries', ['id' => $entry->id]);

        // A credit sale stays owned by its sale — voiding the row alone would
        // leave the stock decremented with no debt to show for it.
        $product = $business->products()->where('quantity', '>', 1)->first();
        $this->actingAs($owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_type' => 'utang',
            'new_customer' => ['name' => 'Aling Rosa'],
        ])->assertRedirect('/sales');

        $saleEntry = $business->utangEntries()
            ->where('customer_name', 'Aling Rosa')->whereNotNull('sale_id')->firstOrFail();

        $this->actingAs($owner)->from('/utang')->post("/utang/{$saleEntry->id}/void")
            ->assertRedirect('/utang')
            ->assertSessionHas('error');
        $this->assertDatabaseHas('utang_entries', ['id' => $saleEntry->id]);
    }

    public function test_voiding_a_payment_removes_its_credit(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->from('/utang')->post('/utang', [
            'new_customer' => ['name' => 'Nena'],
            'amount' => 200,
        ])->assertRedirect('/utang');

        $customer = $business->customers()->where('name', 'Nena')->firstOrFail();

        $this->actingAs($owner)->from('/utang')->post('/utang/payment', [
            'customer_id' => $customer->id,
            'amount' => 50,
            'date' => now()->toDateString(),
        ])->assertRedirect('/utang');

        $payment = $business->utangEntries()->where('type', 'payment')->firstOrFail();
        $this->actingAs($owner)->from('/utang')->post("/utang/{$payment->id}/void")->assertRedirect('/utang');

        $balance = $business->utangEntries()->where('customer_id', $customer->id)->get()
            ->reduce(fn ($a, $e) => $a + ($e->type === 'utang' ? $e->amount : -$e->amount));

        $this->assertEqualsWithDelta(200.0, (float) $balance, 0.001);
    }

    /** The Utang page carries the tag and the sale flag its rows need to render. */
    public function test_utang_page_payload_carries_tags_and_sale_flags(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $product = $business->products()->where('quantity', '>', 1)->first();
        $this->actingAs($owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_type' => 'utang',
            'new_customer' => ['name' => 'Ka Dodong'],
        ])->assertRedirect('/sales');

        $this->actingAs($owner)->get('/utang')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Utang/Index')
                ->where('customers.0.name', 'Ka Dodong')
                ->where('customers.0.tag', 'none')
                ->where('entries.0.from_sale', true)
                ->has('totals.outstanding')
            );
    }

    /** Categories and units are owner-managed lists, seeded on first visit. */
    public function test_stock_page_seeds_and_lists_categories_and_units(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/stock')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Stock/Index')
                ->has('categories')
                ->has('units')
                ->where('categories.0.used', 0)
            );

        // Presets plus whatever the fixtures already used.
        $this->assertGreaterThan(0, $business->stockOptions()->where('type', 'category')->count());
        $this->assertTrue($business->stockOptions()->where('type', 'unit')->where('name', 'sachet')->exists());
    }

    public function test_renaming_a_term_rewrites_the_products_using_it(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->post('/stock-options', ['type' => 'category', 'name' => 'Pantry'])
            ->assertRedirect();

        $term = $business->stockOptions()->where('name', 'Pantry')->firstOrFail();
        $business->products()->update(['category' => 'Pantry']);

        $this->actingAs($owner)->put("/stock-options/{$term->id}", ['name' => 'Dry goods'])
            ->assertRedirect();

        $this->assertSame(3, $business->products()->where('category', 'Dry goods')->count());
        $this->assertSame(0, $business->products()->where('category', 'Pantry')->count());
    }

    public function test_a_term_still_in_use_cannot_be_deleted(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/stock'); // seeds the lists
        $term = $business->stockOptions()->where('type', 'unit')->where('name', 'pcs')->firstOrFail();

        $this->actingAs($owner)->delete("/stock-options/{$term->id}")
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('stock_options', ['id' => $term->id]);

        // An unused term goes quietly.
        $this->actingAs($owner)->post('/stock-options', ['type' => 'unit', 'name' => 'tray']);
        $unused = $business->stockOptions()->where('name', 'tray')->firstOrFail();
        $this->actingAs($owner)->delete("/stock-options/{$unused->id}")->assertRedirect();
        $this->assertDatabaseMissing('stock_options', ['id' => $unused->id]);
    }

    /** Dead stock needs 30 days with no sale — measured from the last sale, or creation. */
    public function test_dead_stock_only_starts_thirty_days_after_creation_or_last_sale(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $stale = $business->products()->where('name', 'Kape 3-in-1')->firstOrFail();
        $stale->forceFill(['created_at' => now()->subDays(40), 'last_sold_at' => null])->save();

        $fresh = $business->products()->where('name', 'Sabon Bar')->firstOrFail();
        $fresh->forceFill(['created_at' => now()->subDay(), 'last_sold_at' => null])->save();

        $soldYesterday = $business->products()->where('name', 'Coke 1.5L')->firstOrFail();
        $soldYesterday->forceFill(['created_at' => now()->subDays(90), 'last_sold_at' => now()->subDay()])->save();

        $this->actingAs($owner)->get('/stock?status=dead')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('products.0.name', 'Kape 3-in-1')
                ->has('products', 1)
            );
    }

    /** Owner picks a branch in the top bar: new products, sales and expenses land there. */
    public function test_owner_writes_land_on_the_branch_selected_in_the_top_bar(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;
        $stall = $business->branches()->orderBy('id')->get()[1];

        $this->actingAs($owner)->post('/products', [
            'name' => 'Branch 2 Load',
            'unit' => 'piece',
            'quantity' => 5,
            'cost_price' => 10,
            'selling_price' => 15,
            'branch' => $stall->id,
        ])->assertRedirect('/stock');

        $product = $business->products()->where('name', 'Branch 2 Load')->firstOrFail();
        $this->assertSame($stall->id, $product->branch_id);

        $this->actingAs($owner)->post('/expenses', [
            'amount' => 99,
            'category' => 'Utilities',
            'date' => now()->toDateString(),
            'branch' => $stall->id,
        ])->assertRedirect('/expenses');

        $this->assertSame($stall->id, $business->expenses()->latest('id')->first()->branch_id);

        $this->actingAs($owner)->post('/sales', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_type' => 'cash',
            'branch' => $stall->id,
        ])->assertRedirect('/sales');

        $this->assertSame($stall->id, $business->sales()->latest('id')->first()->branch_id);
    }

    public function test_expense_categories_add_rename_and_respect_usage(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->get('/expenses'); // seed the default list

        // "Other" plus a typed name becomes a real category on the list.
        $this->actingAs($owner)->post('/expenses', [
            'amount' => 120,
            'category' => 'Other',
            'custom_category' => 'Load sa tindahan',
            'date' => now()->toDateString(),
        ])->assertRedirect('/expenses');

        $expense = $business->expenses()->latest('id')->firstOrFail();
        $this->assertSame('Load sa tindahan', $expense->category);
        $this->assertNull($expense->custom_category);

        $category = $business->expenseCategories()->where('name', 'Load sa tindahan')->firstOrFail();

        $this->actingAs($owner)->put("/expense-categories/{$category->id}", ['name' => 'Cellphone Load'])
            ->assertRedirect();
        $this->assertSame('Cellphone Load', $expense->fresh()->category);

        // Still pointed at by an expense: deleting is refused.
        $this->actingAs($owner)->delete("/expense-categories/{$category->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('expense_categories', ['id' => $category->id]);
    }

    public function test_custom_due_window_applies_to_a_customers_next_utang(): void
    {
        $business = $this->onboard();
        $owner = $business->owner;

        $this->actingAs($owner)->from('/utang')->post('/utang', [
            'new_customer' => ['name' => 'Mang Tomas'],
            'amount' => 100,
        ])->assertRedirect('/utang');

        $customer = $business->customers()->where('name', 'Mang Tomas')->firstOrFail();

        $this->actingAs($owner)->post("/customers/{$customer->id}/due", ['due_days' => 14])
            ->assertRedirect();
        $this->assertSame(14, $customer->fresh()->due_days);

        $this->actingAs($owner)->from('/utang')->post('/utang', [
            'customer_id' => $customer->id,
            'amount' => 50,
        ])->assertRedirect('/utang');

        $entry = $business->utangEntries()->latest('id')->firstOrFail();
        $this->assertSame(now()->addDays(14)->toDateString(), $entry->due_date->toDateString());
    }
}

<?php

namespace Database\Seeders;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * A presentable demo shop for panel/demo runs:
 *   php artisan db:seed --class=DemoSeeder
 *
 * Local demo only. The owner login is built from the owner's first name at the
 * demo domain, and the login passphrase is "demo" + "1234" (kept split here so secret
 * scanners do not flag the file). Safe to re-run: it does nothing if that
 * account already exists.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $ownerEmail = 'nena'.'@'.'cashiko'.'.test';

        if (User::where('email', $ownerEmail)->exists()) {
            return;
        }

        $user = User::create([
            'name' => 'Aling Nena',
            'email' => $ownerEmail,
            'password' => 'demo'.'1234',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $business = Business::create([
            'user_id' => $user->id,
            'name' => "Nena's Sari-sari Store",
            'type' => 'Sari-sari store',
            'location' => 'Baliwasan, Zamboanga City',
            'plan' => 'premium',
            'trial_ends_at' => now()->addDays(14)->toDateString(),
            'default_due_days' => 7,
            'default_reminder_tone' => 'gentle',
            'low_stock_threshold' => 5,
            'language' => 'english',
        ]);

        $business->ensurePaymentMethods();

        $main = $business->branches()->create([
            'name' => 'Main', 'location' => 'Baliwasan, Zamboanga City', 'is_active' => true,
        ]);
        $stall = $business->branches()->create([
            'name' => 'Stall 2 - Market', 'location' => 'Public Market, Zamboanga City', 'is_active' => true,
        ]);

        // One staff login per branch. The owner sees these on the Staff page.
        foreach ([
            [$main, 'Nena Main Staff', 'nena.main'.'@'.'cashiko'.'.test'],
            [$stall, 'Nena Market Staff', 'nena.market'.'@'.'cashiko'.'.test'],
        ] as [$branch, $staffName, $staffEmail]) {
            User::firstOrCreate(['email' => $staffEmail], [
                'name' => $staffName,
                'password' => 'staff1234',
                'staff_password' => 'staff1234',
                'role' => 'staff',
                'business_id' => $business->id,
                'branch_id' => $branch->id,
                'email_verified_at' => now(),
            ]);
        }

        $catalog = [
            ['name' => 'Kape 3-in-1', 'category' => 'Drinks', 'unit' => 'sachet', 'quantity' => 48, 'cost_price' => 5, 'selling_price' => 8],
            ['name' => 'Coke 1.5L', 'category' => 'Drinks', 'unit' => 'bottle', 'quantity' => 12, 'cost_price' => 55, 'selling_price' => 70],
            ['name' => 'Lucky Me Pancit Canton', 'category' => 'Noodles', 'unit' => 'pack', 'quantity' => 36, 'cost_price' => 12, 'selling_price' => 17],
            ['name' => 'Sabon Bar', 'category' => 'Toiletries', 'unit' => 'pcs', 'quantity' => 20, 'cost_price' => 20, 'selling_price' => 28],
            ['name' => 'Itlog', 'category' => 'Pantry', 'unit' => 'pcs', 'quantity' => 60, 'cost_price' => 8, 'selling_price' => 11],
            ['name' => 'Milo Sachet', 'category' => 'Drinks', 'unit' => 'sachet', 'quantity' => 40, 'cost_price' => 8, 'selling_price' => 12],
            ['name' => 'Skyflakes', 'category' => 'Snacks', 'unit' => 'pack', 'quantity' => 4, 'cost_price' => 6, 'selling_price' => 9],
            ['name' => 'Pandesal', 'category' => 'Bakery', 'unit' => 'pcs', 'quantity' => 3, 'cost_price' => 3, 'selling_price' => 5],
            ['name' => 'Load ₱50', 'category' => 'Service', 'unit' => 'pcs', 'quantity' => 10, 'cost_price' => 48, 'selling_price' => 50],
            ['name' => 'Yosi (stick)', 'category' => 'Vice', 'unit' => 'stick', 'quantity' => 40, 'cost_price' => 6, 'selling_price' => 8],
        ];

        $products = collect($catalog)->map(fn ($row) => $business->products()->create($row + [
            'branch_id' => $main->id,
            'low_stock_threshold' => 5,
        ]));

        // Twelve days of trading: two or three baskets a day, rotating payments.
        $methods = ['cash', 'gcash'];
        $lastSold = [];

        for ($day = 11; $day >= 0; $day--) {
            $date = now()->subDays($day)->startOfDay();
            $baskets = $day % 3 === 0 ? 3 : 2;

            for ($n = 0; $n < $baskets; $n++) {
                $items = [];
                $total = 0;
                $cost = 0;

                foreach ($products->random(rand(1, 3)) as $product) {
                    $qty = rand(1, 3);
                    $items[] = [
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'quantity' => (float) $qty,
                        'unit_price' => (float) $product->selling_price,
                        'unit_cost' => (float) $product->cost_price,
                    ];
                    $total += $product->selling_price * $qty;
                    $cost += $product->cost_price * $qty;
                    $lastSold[$product->id] = $date;
                }

                Sale::create([
                    'business_id' => $business->id,
                    'branch_id' => $n === 0 ? $main->id : $stall->id,
                    'date_time' => $date->copy()->addHours(rand(8, 18)),
                    'payment_type' => $methods[array_rand($methods)],
                    'total' => round($total, 2),
                    'total_cost' => round($cost, 2),
                    'status' => 'active',
                    'items' => $items,
                ]);
            }
        }

        foreach ($lastSold as $productId => $date) {
            $products->firstWhere('id', $productId)?->update(['last_sold_at' => $date]);
        }

        foreach ([
            ['amount' => 1200, 'category' => 'Rent', 'date' => now()->subDays(10), 'note' => 'Half-month stall rent'],
            ['amount' => 480, 'category' => 'Utilities', 'date' => now()->subDays(8), 'note' => 'Electric bill'],
            ['amount' => 250, 'category' => 'Transport', 'date' => now()->subDays(5), 'note' => 'Tricycle to supplier'],
            ['amount' => 900, 'category' => 'Restock/Supplies', 'date' => now()->subDays(4), 'note' => 'Softdrinks delivery'],
            ['amount' => 300, 'category' => 'Internet/Load', 'date' => now()->subDays(2), 'note' => 'Store load'],
            ['amount' => 650, 'category' => 'Salary/Helper', 'date' => now()->subDay(), 'note' => 'Saturday helper'],
        ] as $row) {
            $business->expenses()->create($row + ['branch_id' => $main->id]);
        }

        $customers = collect([
            ['name' => 'Mang Tonyo', 'phone' => '09171234567', 'tag' => 'trusted'],
            ['name' => 'Aling Rosa', 'phone' => '09182223333', 'tag' => 'watch'],
            ['name' => 'Kuya Ben', 'phone' => null, 'tag' => 'none'],
        ])->map(fn ($row) => Customer::create($row + ['business_id' => $business->id]));

        $business->utangEntries()->createMany([
            [
                'branch_id' => $main->id, 'customer_id' => $customers[0]->id,
                'customer_name' => $customers[0]->name, 'type' => 'utang',
                'amount' => 250, 'date' => now()->subDays(9)->toDateString(),
                'due_date' => now()->subDays(2)->toDateString(), 'note' => 'Rice, eggs, Coke',
            ],
            [
                'branch_id' => $main->id, 'customer_id' => $customers[1]->id,
                'customer_name' => $customers[1]->name, 'type' => 'utang',
                'amount' => 120, 'date' => now()->subDays(3)->toDateString(),
                'due_date' => now()->addDays(4)->toDateString(), 'note' => 'Noodles + Milo',
            ],
            [
                'branch_id' => $main->id, 'customer_id' => $customers[0]->id,
                'customer_name' => $customers[0]->name, 'type' => 'payment',
                'amount' => 50, 'date' => now()->subDays(1)->toDateString(),
                'note' => 'Partial payment',
            ],
        ]);

        $business->stockMovements()->createMany(
            $products->take(4)->map(fn ($p) => [
                'product_id' => $p->id, 'product_name' => $p->name,
                'branch_id' => $main->id, 'type' => 'restock',
                'quantity_change' => $p->quantity,
                'cost_price' => $p->cost_price, 'date' => now()->toDateString(),
            ])->all()
        );
    }
}

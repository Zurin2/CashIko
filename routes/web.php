<?php

use App\Http\Controllers\AssistantController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\DailyController;
use App\Http\Controllers\DataController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PayMongoWebhookController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StockOptionController;
use App\Http\Controllers\SuperadminController;
use App\Http\Controllers\SuperadminPromoController;
use App\Http\Controllers\UtangController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/* Public landing (§8.1): logged-in users go straight to /home. */
Route::get('/', function () {
    if (auth()->check()) {
        $user = auth()->user();

        return redirect()->to($user->business || $user->isStaff() ? '/home' : '/onboarding');
    }

    return Inertia::render('Landing', [
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
    ]);
})->name('landing');

Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding.show');
    Route::post('/onboarding', [OnboardingController::class, 'store'])->name('onboarding.store');
});

Route::middleware(['auth', 'business', 'staff.section'])->group(function () {
    Route::get('/home', [HomeController::class, 'index'])->name('home');

    // Sales + POS (§8.4–8.5)
    Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
    Route::post('/sales', [SaleController::class, 'store'])->name('sales.store');
    Route::post('/sales/{sale}/void', [SaleController::class, 'void'])->name('sales.void');

    // Stock (§8.6)
    Route::get('/stock', [ProductController::class, 'index'])->name('stock.index');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::post('/products/{product}', [ProductController::class, 'update'])->name('products.update');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
    Route::post('/products/{product}/restock', [ProductController::class, 'restock'])->name('products.restock');
    Route::post('/stock/bulk-restock', [ProductController::class, 'bulkRestock'])->name('stock.bulk-restock');
    Route::post('/photos', [ProductController::class, 'uploadPhoto'])->name('photos.store');

    // Categories & units (owner-managed terms for the Stock page)
    Route::post('/stock-options', [StockOptionController::class, 'store'])->name('stock-options.store');
    Route::put('/stock-options/{option}', [StockOptionController::class, 'update'])->name('stock-options.update');
    Route::delete('/stock-options/{option}', [StockOptionController::class, 'destroy'])->name('stock-options.destroy');

    // Utang (§8.7)
    Route::get('/utang', [UtangController::class, 'index'])->name('utang.index');
    Route::post('/utang', [UtangController::class, 'storeUtang'])->name('utang.store');
    Route::post('/utang/payment', [UtangController::class, 'storePayment'])->name('utang.payment');
    Route::post('/utang/{entry}/void', [UtangController::class, 'voidEntry'])->name('utang.void');
    Route::post('/customers/{customer}/tag', [UtangController::class, 'setTag'])->name('customers.tag');
    Route::post('/customers/{customer}/due', [UtangController::class, 'setDueDays'])->name('customers.due');

    // Gastos (§8.8)
    Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');

    // Owner-managed expense categories (same pattern as stock categories)
    Route::post('/expense-categories', [ExpenseCategoryController::class, 'store'])->name('expense-categories.store');
    Route::put('/expense-categories/{category}', [ExpenseCategoryController::class, 'update'])->name('expense-categories.update');
    Route::delete('/expense-categories/{category}', [ExpenseCategoryController::class, 'destroy'])->name('expense-categories.destroy');

    // Insights
    Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
    Route::get('/reports/csv', [ReportsController::class, 'csv'])->name('reports.csv');
    Route::get('/reports/print', [ReportsController::class, 'print'])->name('reports.print');
    Route::get('/daily', [DailyController::class, 'index'])->name('daily.index');

    // Branches (prem, §8.11)
    Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
    Route::post('/branches', [BranchController::class, 'store'])->name('branches.store');
    Route::post('/branches/{branch}', [BranchController::class, 'update'])->name('branches.update');
    Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->name('branches.destroy');

    // Staff accounts (owner only): one login per branch, credentials visible.
    Route::middleware('admin')->group(function () {
        Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('/staff', [StaffController::class, 'store'])->name('staff.store');
        Route::post('/staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
        Route::delete('/staff/{staff}', [StaffController::class, 'destroy'])->name('staff.destroy');
    });

    // Assistant (prem, §8.12)
    Route::get('/assistant', [AssistantController::class, 'index'])->name('assistant.index');
    Route::post('/assistant/ask', [AssistantController::class, 'ask'])->name('assistant.ask');
    Route::post('/assistant/clear', [AssistantController::class, 'clear'])->name('assistant.clear');

    // Plans + billing (checkout is a mock PayMongo flow until live keys exist)
    Route::get('/pricing', [PricingController::class, 'index'])->name('pricing.index');
    Route::post('/pricing', [PricingController::class, 'setPlan'])->name('pricing.plan');
    Route::get('/billing/checkout/{plan}', [BillingController::class, 'show'])->name('billing.checkout');
    Route::post('/billing/checkout', [BillingController::class, 'checkout'])->name('billing.pay');
    Route::get('/billing/gateway/{payment}', [BillingController::class, 'gateway'])->name('billing.gateway');
    Route::post('/billing/gateway/{payment}/authorize', [BillingController::class, 'authorizePayment'])->name('billing.authorize');
    Route::post('/billing/gateway/{payment}/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
    Route::get('/billing/receipt/{payment}', [BillingController::class, 'receipt'])->name('billing.receipt');
    Route::post('/billing/downgrade', [BillingController::class, 'downgrade'])->name('billing.downgrade');
    Route::post('/billing/downgrade/cancel', [BillingController::class, 'cancelDowngrade'])->name('billing.cancel-downgrade');
    // Owner-only reset from Settings; a paid plan is re-entered through checkout.
    Route::post('/billing/plan/reset', [BillingController::class, 'resetPlan'])->middleware('admin')->name('billing.reset');
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::post('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/payment-methods', [SettingsController::class, 'addPaymentMethod'])->name('settings.payment-methods.add');
    Route::post('/settings/payment-methods/{method}', [SettingsController::class, 'savePaymentMethod'])->name('settings.payment-methods.save');
    Route::delete('/settings/payment-methods/{method}', [SettingsController::class, 'destroyPaymentMethod'])->name('settings.payment-methods.destroy');
    Route::post('/data/reset', [DataController::class, 'reset'])->name('data.reset');

    Route::get('/more', fn () => Inertia::render('More/Index'))->name('more');
});

Route::middleware(['auth', 'superadmin'])->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/', [SuperadminController::class, 'index'])->name('index');
    Route::post('/promos', [SuperadminPromoController::class, 'store'])->name('promos.store');
    Route::put('/promos/{promo}', [SuperadminPromoController::class, 'update'])->name('promos.update');
    Route::post('/promos/{promo}/toggle', [SuperadminPromoController::class, 'toggle'])->name('promos.toggle');
    Route::delete('/promos/{promo}', [SuperadminPromoController::class, 'destroy'])->name('promos.destroy');
});

Route::get('/photo/{path}', [PhotoController::class, 'view'])
    ->where('path', '.*')
    ->middleware('signed')
    ->name('photo.view');

// PayMongo events are server-to-server; CSRF does not apply (see bootstrap/app.php).
Route::post('/webhooks/paymongo', PayMongoWebhookController::class)->name('webhooks.paymongo');

require __DIR__.'/auth.php';

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing history: one row per paid (or attempted) cycle and one row per
 * subscription period.
 *
 * `subscriptions` is the source of truth for the prorated upgrade credit: the
 * price actually paid for the active row and its period start/end. `payments`
 * keeps the checkout snapshot (price, credit, amount due) so a receipt never
 * depends on today's catalogue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('plan', 16);
            $table->decimal('price', 10, 2);
            $table->string('status', 16)->default('active'); // active | upgraded | canceled | expired
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->timestamp('ended_at')->nullable();
            $table->string('scheduled_plan', 16)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 64)->unique();
            $table->string('gateway', 32)->default('paymongo_mock');
            $table->string('gateway_ref', 128)->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->string('plan', 16);
            $table->string('method', 16);
            $table->string('currency', 3)->default('PHP');
            $table->decimal('price', 10, 2);
            $table->decimal('credit', 10, 2)->default(0);
            $table->decimal('amount', 10, 2);
            $table->string('status', 16)->default('pending'); // pending | paid | failed | canceled
            $table->json('meta')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('subscriptions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promo codes for the checkout: a percentage or fixed discount, plus optional
 * bonus days added to the new subscription period (the "extended trial").
 *
 * Redemptions are tracked per business so a code can only be used once by the
 * same shop. `payments` keeps the frozen discount and bonus-day snapshot so a
 * receipt never depends on today's promo settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promo_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('description', 160)->nullable();
            $table->string('discount_type', 16)->default('percent'); // percent | fixed
            $table->decimal('discount_value', 10, 2)->default(0);
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('redemptions_count')->default(0);
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('promo_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promo_code_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('discount', 10, 2)->default(0);
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->timestamps();

            $table->unique(['promo_code_id', 'business_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('promo_code_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('discount', 10, 2)->default(0);
            $table->unsignedSmallInteger('trial_days')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('promo_code_id');
            $table->dropColumn(['discount', 'trial_days']);
        });

        Schema::dropIfExists('promo_redemptions');
        Schema::dropIfExists('promo_codes');
    }
};

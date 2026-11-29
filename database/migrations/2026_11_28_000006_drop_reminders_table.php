<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reminders are gone: v1 ships no SMS or email provider, so nothing may pretend
 * to send one. The table had no writer left and no rows, and the model plus the
 * `Business::reminders()` relation are deleted with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('reminders');
    }

    public function down(): void
    {
        Schema::create('reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('customer_name');
            $table->text('message');
            $table->string('tone')->default('gentle');
            $table->string('status')->default('draft');
            $table->date('date');
            $table->timestamps();
        });
    }
};

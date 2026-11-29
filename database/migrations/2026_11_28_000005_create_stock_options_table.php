<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-managed category and unit lists (Stock §8.6).
 *
 * Products keep storing `category`/`unit` as plain strings — that is what the
 * POS and reports already read — so this table is the *vocabulary*, not a
 * foreign key. Renaming a term rewrites the matching product rows; deleting is
 * refused while any product still uses it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16); // category | unit
            $table->string('name', 60);
            $table->timestamps();

            $table->unique(['business_id', 'type', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_options');
    }
};

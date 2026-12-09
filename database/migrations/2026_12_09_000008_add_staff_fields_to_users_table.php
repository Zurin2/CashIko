<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff accounts. Owners stay `role = admin` (the default, so existing rows and
 * onboarding users need no backfill). A staff account is pinned to one branch
 * and owns no Business of its own; `business_id` keeps it attached to the
 * tenant, `branch_id` is the hard scope. `staff_password` is an encrypted copy
 * so the admin staff page can show the login the owner handed out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('admin')->index();
            $table->foreignId('business_id')->nullable()->constrained('businesses')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->text('staff_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn(['role', 'staff_password']);
        });
    }
};

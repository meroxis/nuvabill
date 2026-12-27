<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the clients who sign up from now on and still have to confirm their email address. Every
 * client who is already there stays unmarked, so nobody is asked to confirm, or kept out, later.
 *
 * Safe to run again: the column is only added when it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('clients', 'must_confirm_email')) {
            Schema::table('clients', fn (Blueprint $table) => $table->boolean('must_confirm_email')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clients', 'must_confirm_email')) {
            Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('must_confirm_email'));
        }
    }
};

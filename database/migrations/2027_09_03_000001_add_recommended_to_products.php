<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The "Recommended" badge staff can put on a plan in the store.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'is_recommended')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('is_recommended')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'is_recommended')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('is_recommended');
            });
        }
    }
};

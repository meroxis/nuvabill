<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More people of one client who get copies of the emails they choose, such as a bookkeeper.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('client_contacts')) {
            return;
        }

        Schema::create('client_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('email', 190);
            $table->string('phone', 40)->nullable();
            $table->boolean('gets_billing')->default(false);
            $table->boolean('gets_services')->default(false);
            $table->boolean('gets_support')->default(false);
            $table->timestamps();
            $table->unique(['client_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_contacts');
    }
};

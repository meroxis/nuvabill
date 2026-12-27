<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which client an email in the support mailbox belongs to, so it is still found after the client
 * changes their address.
 *
 * Safe to run again: the column is only added when it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ticket_emails', 'client_id')) {
            Schema::table('ticket_emails', fn (Blueprint $table) => $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ticket_emails', 'client_id')) {
            Schema::table('ticket_emails', fn (Blueprint $table) => $table->dropConstrainedForeignId('client_id'));
        }
    }
};

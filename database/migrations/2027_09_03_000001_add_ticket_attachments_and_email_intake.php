<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files on ticket messages, and a log of the emails read from the support mailbox.
 *
 * Safe to run again: each table is only made when it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ticket_attachments')) {
            Schema::create('ticket_attachments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ticket_reply_id')->constrained()->cascadeOnDelete();
                // The name shown to people. The file itself is stored under "path", a random name.
                $table->string('name', 160);
                $table->string('path', 160);
                $table->string('mime', 100);
                $table->unsignedBigInteger('size');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ticket_emails')) {
            Schema::create('ticket_emails', function (Blueprint $table) {
                $table->id();
                // SHA-256 of what makes the email unique, so the same email never counts twice.
                $table->string('fingerprint', 64)->unique();
                $table->string('from_address', 190)->nullable()->index();
                $table->string('subject', 190)->nullable();
                $table->string('result', 20);
                $table->string('reason', 30)->nullable();
                $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();
                $table->timestamps();
                $table->index('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_emails');
        Schema::dropIfExists('ticket_attachments');
    }
};

<?php

use Database\Seeders\DefaultDataSeeder;
use Database\Seeders\EmailTemplateTranslations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clients asking to cancel a service, now or at the end of the period they paid for, with the
 * emails about it in every language. Safe to run again and during an automatic update.
 */
return new class extends Migration
{
    private const TEMPLATE_KEYS = ['service.cancel_requested', 'service.cancel_declined', 'service.cancelled', 'admin.cancel_requested'];

    public function up(): void
    {
        if (! Schema::hasTable('cancellation_requests')) {
            Schema::create('cancellation_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('service_id')->constrained()->cascadeOnDelete();
                $table->foreignId('client_id')->constrained()->cascadeOnDelete();
                $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
                $table->string('timing', 20);
                $table->date('ends_on')->nullable();
                $table->text('reason')->nullable();
                $table->string('status', 20)->default('open');
                $table->text('staff_reply')->nullable();
                $table->timestamp('handled_at')->nullable();
                $table->timestamps();

                $table->index(['service_id', 'status']);
                $table->index(['status', 'ends_on']);
            });
        }

        $now = now();

        foreach (DefaultDataSeeder::templates() as $key => [$name, $subject, $body]) {
            if (in_array($key, self::TEMPLATE_KEYS, true) && ! DB::table('email_templates')->where('key', $key)->exists()) {
                DB::table('email_templates')->insert([
                    'key' => $key,
                    'name' => $name,
                    'subject' => $subject,
                    'body' => $body,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        EmailTemplateTranslations::install(self::TEMPLATE_KEYS);
    }

    public function down(): void
    {
        $templates = DB::table('email_templates')->whereIn('key', self::TEMPLATE_KEYS)->pluck('id');

        DB::table('email_template_translations')->whereIn('email_template_id', $templates)->delete();
        DB::table('email_templates')->whereIn('id', $templates)->delete();
        Schema::dropIfExists('cancellation_requests');
    }
};

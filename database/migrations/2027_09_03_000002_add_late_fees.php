<?php

use Database\Seeders\DefaultDataSeeder;
use Database\Seeders\EmailTemplateTranslations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Late fees: when an invoice got its fee, so it never gets a second one, and the email about it.
 * The fee itself is off until staff turn it on in Settings → General.
 */
return new class extends Migration
{
    private const TEMPLATE = 'invoice.late_fee';

    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'late_fee_at')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->timestamp('late_fee_at')->nullable();
            });
        }

        // A new site has no templates yet; its seeder adds them all.
        if (DB::table('email_templates')->where('key', self::TEMPLATE)->exists() || DB::table('email_templates')->doesntExist()) {
            return;
        }

        [$name, $subject, $body] = DefaultDataSeeder::templates()[self::TEMPLATE];

        DB::table('email_templates')->insert([
            'key' => self::TEMPLATE,
            'name' => $name,
            'subject' => $subject,
            'body' => $body,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        EmailTemplateTranslations::install([self::TEMPLATE]);
    }

    public function down(): void
    {
        DB::table('email_templates')->where('key', self::TEMPLATE)->delete();

        if (Schema::hasColumn('invoices', 'late_fee_at')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('late_fee_at');
            });
        }
    }
};

<?php

namespace App\Console\Commands;

use App\Automation\DailyAutomation;
use App\Support\Activity;
use App\Support\Settings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('nuvabill:cron')]
#[Description('Run the daily billing automation: renewal invoices, reminders, suspensions and terminations')]
class RunDailyAutomation extends Command
{
    public function handle(DailyAutomation $automation, Settings $settings): int
    {
        if (! setting('automation.enabled')) {
            $this->components->warn('Automation is turned off in Settings → Automation.');

            return self::SUCCESS;
        }

        $summary = $automation->run();

        if ($summary === null) {
            $this->components->warn('Another automation run is busy right now; it does the work, so this one stops.');

            return self::SUCCESS;
        }

        $settings->set('automation.last_run_at', now()->toIso8601String());

        $line = "Invoices created: {$summary['invoices']}, charged automatically: {$summary['charged']} (failed: {$summary['charge_failed']}), late fees: {$summary['late_fees']}, reminders: {$summary['reminders']}, suspended: {$summary['suspended']}, terminated: {$summary['terminated']}, failed: {$summary['failed']}, domains expired: {$summary['domains_expired']}, commissions released: {$summary['commissions']}, unpaid orders cancelled: {$summary['orders_cancelled']}";

        Activity::log('automation.run', 'Daily automation: '.$line);
        $this->components->info($line);

        return self::SUCCESS;
    }
}

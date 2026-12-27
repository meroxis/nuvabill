<?php

namespace App\Console\Commands;

use App\Tickets\Mailbox;
use App\Tickets\MailIntake;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('nuvabill:ticket-mail')]
#[Description('Read the support mailbox: emails from clients become tickets and replies')]
class ReadTicketMail extends Command
{
    /**
     * An email with files is held in memory a few times over while it is checked.
     */
    private const MEMORY = '512M';

    public function handle(MailIntake $intake): int
    {
        if (! Mailbox::isOn()) {
            $this->components->info('No support mailbox is connected.');

            return self::SUCCESS;
        }

        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($limit > 0 && $limit < ini_parse_quantity(self::MEMORY)) {
            @ini_set('memory_limit', self::MEMORY);
        }

        try {
            $read = $intake->run();
        } catch (Throwable $exception) {
            // Kept for the settings page and the dashboard, so the log does not fill up every minute.
            $this->components->error('The support mailbox could not be read: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Emails read: {$read}");

        return self::SUCCESS;
    }
}

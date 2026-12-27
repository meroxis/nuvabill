<?php

namespace Tests\Feature\Tickets;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketDepartment;
use App\Models\TicketEmail;
use App\Models\TicketReply;
use App\Support\AttentionList;
use App\Support\ClientPrivacy;
use App\Support\TicketDesk;
use App\Tickets\DkimVerifier;
use App\Tickets\Mailbox;
use App\Tickets\MailIntake;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Tickets by email: who counts as the sender, what is kept, and what is left alone.
 */
class TicketMailTest extends TestCase
{
    use RefreshDatabase;

    private const SUPPORT = 'support@host.test';

    private static ?string $privateKey = null;

    private static string $publicKey = '';

    private Client $client;

    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->setSettings([
            'tickets.mail' => true,
            'tickets.mail_address' => self::SUPPORT,
            'tickets.mail_host' => 'mail.host.test',
            'tickets.mail_username' => self::SUPPORT,
            'tickets.mail_password' => 'secret',
            'tickets.mail_validity' => 1,
        ]);

        if (self::$privateKey === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, self::$privateKey);
            self::$publicKey = (string) preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        }

        DkimVerifier::$resolveUsing = fn (string $name): array => match ($name) {
            'mail._domainkey.client.test', 'mail._domainkey.evil.test' => ['v=DKIM1; k=rsa; p='.self::$publicKey],
            default => [],
        };

        $this->client = Client::factory()->create(['email' => 'dana@client.test', 'first_name' => 'Dana']);
        $this->mailbox = new FakeMailbox;
        $this->app->instance(Mailbox::class, $this->mailbox);
    }

    protected function tearDown(): void
    {
        DkimVerifier::$resolveUsing = null;

        parent::tearDown();
    }

    public function test_a_signed_email_from_a_client_opens_a_ticket(): void
    {
        $department = TicketDepartment::factory()->create();
        $this->setSettings(['tickets.mail_department' => $department->id]);

        $log = $this->receive($this->signed($this->email('Re: My site is down', "Hello,\nit shows an error.")));

        $this->assertSame(TicketEmail::OPENED, $log?->result);
        $ticket = Ticket::query()->sole();
        $this->assertSame(['My site is down', $this->client->id, $department->id], [$ticket->subject, $ticket->client_id, $ticket->ticket_department_id]);
        $this->assertSame(["Hello,\nit shows an error.", 'email', 'client'], [$ticket->replies[0]->message, $ticket->replies[0]->channel, $ticket->replies[0]->author_type]);

        $this->actingAs(Admin::factory()->create(), 'admin')->get(route('admin.tickets.show', $ticket))->assertOk()->assertSee('via Email');
    }

    public function test_a_made_up_sender_opens_nothing_and_the_client_is_told_once(): void
    {
        $plain = $this->email('Change my email', 'Please change my email to evil@evil.test');

        $this->assertSame('unconfirmed', $this->receive($plain->toString())?->reason);
        // Signed, but by another domain.
        $this->assertSame('unconfirmed', $this->receive($this->signed($this->email('Hi', 'Hi'), 'evil.test'))?->reason);

        $this->assertSame(0, Ticket::query()->count());
        $told = $this->sentTo('dana@client.test');
        $this->assertCount(1, $told);
        $this->assertStringNotContainsString('evil', $told[0]->getHtmlBody());
        $this->assertSame('auto-replied', $told[0]->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
    }

    public function test_changed_signed_emails_do_not_count(): void
    {
        $signed = $this->signed($this->email('Hi', 'Please restart my server'));

        foreach ([
            'text' => str_replace('restart', 'delete', $signed),
            'subject' => str_replace('Subject: Hi', 'Subject: Ho', $signed),
            'second sender' => "From: boss@client.test\r\n".$signed,
            'length tag' => (string) preg_replace('/^DKIM-Signature: /m', 'DKIM-Signature: l=5; ', $signed),
            'old checksum' => str_replace('rsa-sha256', 'rsa-sha1', $signed),
        ] as $change => $source) {
            $this->assertNotSame($signed, $source, $change);
            $this->assertNull((new DkimVerifier)->signature($source, 'dana@client.test'), $change);
            $this->assertSame(TicketEmail::SKIPPED, $this->receive(str_replace('Message-ID: <', 'Message-ID: <'.md5($change), $source))?->result, $change);
        }

        $this->assertSame(0, Ticket::query()->count());
        $this->assertNotNull((new DkimVerifier)->signature($signed, 'dana@client.test'));
        // A company's mail server may sign for its subdomains, but not the other way around.
        $this->assertNotNull((new DkimVerifier)->signature($this->signed($this->email('Hi', 'Hi', 'dana@shop.client.test')), 'dana@shop.client.test'));
        $this->assertNull((new DkimVerifier)->signature($this->signed($this->email('Hi', 'Hi', 'dana@test')), 'dana@test'));
    }

    public function test_the_known_signature_of_the_standard_is_accepted(): void
    {
        // RFC 8463, appendix A: the same email signed with Ed25519 and RSA.
        DkimVerifier::$resolveUsing = fn (string $name): array => $name === 'brisbane._domainkey.football.example.com' ? ['v=DKIM1; k=ed25519; p=11qYAYKxCrfVS/7TyWQHOg7hcvPapiMlrwIaaPcHURo='] : [];
        $source = implode("\r\n", [
            'DKIM-Signature: v=1; a=ed25519-sha256; c=relaxed/relaxed;',
            ' d=football.example.com; i=@football.example.com;',
            ' q=dns/txt; s=brisbane; t=1528637909; h=from : to :',
            ' subject : date : message-id : from : subject : date;',
            ' bh=2jUSOH9NhtVGCQWNr9BrIAPreKQjO6Sn7XIkfJVOzv8=;',
            ' b=/gCrinpcQOoIfuHNQIbq4pgh9kyIK3AQUdt9OdqQehSwhEIug4D11Bus',
            ' Fa3bT3FY5OsU7ZbnKELq+eXdp1Q1Dw==',
            'From: Joe SixPack <joe@football.example.com>',
            'To: Suzie Q <suzie@shopping.example.net>',
            'Subject: Is dinner ready?',
            'Date: Fri, 11 Jul 2003 21:00:37 -0700 (PDT)',
            'Message-ID: <20030712040037.46341.5F8J@football.example.com>',
            '', 'Hi.', '', 'We lost the game.  Are you hungry yet?', '', 'Joe.', '',
        ]);

        $this->assertNotNull((new DkimVerifier)->signature($source, 'joe@football.example.com'));
        $this->assertNull((new DkimVerifier)->signature(str_replace('hungry', 'angry', $source), 'joe@football.example.com'));
    }

    public function test_answering_a_ticket_email_adds_a_reply_without_the_old_text(): void
    {
        $ticket = $this->openTicket();
        app(TicketDesk::class)->replyAsStaff($ticket, Admin::factory()->create(), 'Which page?');
        $sent = $this->sentTo('dana@client.test');
        $sent = end($sent);

        $this->assertSame(self::SUPPORT, $sent->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString('##- Write your reply above this line -##', (string) $sent->getHtmlBody());

        // Not signed: the reference from the ticket email is the proof.
        $answer = $this->email('Re: anything', "The home page.\n\nOn Sun, 27 Dec 2026 at 10:00, Support\n<support@host.test> wrote:\n\n> ##- Write your reply above\n> this line -##\n> Which page?");
        $answer->getHeaders()->addTextHeader('References', $sent->getHeaders()->get('References')->getBodyAsString());

        $this->assertSame(TicketEmail::REPLIED, $this->receive($answer->toString())?->result);
        $this->assertSame('The home page.', $ticket->replies()->reorder('id', 'desc')->first()?->message);
        $this->assertSame('customer_reply', $ticket->fresh()->status->value);
    }

    public function test_the_reference_only_works_for_the_client_of_the_ticket(): void
    {
        $ticket = $this->openTicket();
        $reference = $this->sentTo('dana@client.test')[0]->getHeaders()->get('References')->getBodyAsString();
        Client::factory()->create(['email' => 'mallory@evil.test']);

        // Someone who got the email forwarded, writing as themselves.
        $email = $this->email("[Ticket #{$ticket->number}] Hi", 'Let me in', 'mallory@evil.test');
        $email->getHeaders()->addTextHeader('References', $reference);
        $this->assertSame('unconfirmed', $this->receive($email->toString())?->reason);

        // Confirmed, it becomes their own new ticket.
        $email->getHeaders()->get('Message-ID')?->setBody('confirmed@mail.test');
        $this->assertSame(TicketEmail::OPENED, $this->receive($this->signed($email, 'evil.test'))?->result);
        $this->assertSame('Hi', Ticket::query()->latest('id')->first()?->subject);

        // A guessed reference.
        $guess = $this->email('Hi', 'Hi');
        $guess->getHeaders()->addTextHeader('References', "<ticket.{$ticket->number}.".str_repeat('a', 32).'@host.test>');
        $this->assertSame('unconfirmed', $this->receive($guess->toString())?->reason);

        $this->assertSame(1, $ticket->replies()->count());
    }

    public function test_a_signed_email_finds_its_ticket_by_the_number_in_the_subject(): void
    {
        $ticket = $this->openTicket();

        $this->assertSame(TicketEmail::REPLIED, $this->receive($this->signed($this->email("AW: [Ticket #{$ticket->number}] Help", 'More')))?->result);
        $this->assertSame(2, $ticket->replies()->count());
    }

    public function test_unknown_senders_get_an_answer_only_when_their_address_is_real(): void
    {
        $this->assertSame('unknown', $this->receive($this->email('Hi', 'Hi', 'new@evil.test')->toString())?->reason);
        $this->assertCount(0, $this->sentTo('new@evil.test'));

        $this->assertSame('unknown', $this->receive($this->signed($this->email('Hi', 'Hi', 'new@evil.test'), 'evil.test'))?->reason);
        $this->assertCount(1, $this->sentTo('new@evil.test'));
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_automatic_own_and_closed_senders_are_skipped(): void
    {
        $away = $this->email('Out of office', 'I am away');
        $away->getHeaders()->addTextHeader('Auto-Submitted', 'auto-replied');
        $this->assertSame('automatic', $this->receive($this->signed($away))?->reason);
        $this->assertSame('own', $this->receive($this->email('New ticket', 'Alert', self::SUPPORT)->toString())?->reason);

        Admin::factory()->create(['email' => 'staff@host.test']);
        $this->assertSame('own', $this->receive($this->email('Hi', 'Hi', 'staff@host.test')->toString())?->reason);

        $this->client->update(['status' => 'closed']);
        $this->assertSame('closed', $this->receive($this->signed($this->email('Hi', 'Hi')))?->reason);
        $this->assertSame([], $this->sentTo('dana@client.test'));
    }

    public function test_an_email_sent_to_someone_else_and_passed_on_does_not_count(): void
    {
        $email = $this->email('Cancel it', 'Please cancel it');
        $email->to('friend@evil.test');

        $this->assertSame('unconfirmed', $this->receive($this->signed($email))?->reason);
    }

    public function test_the_same_email_counts_once_even_with_a_new_message_id(): void
    {
        $source = $this->signed($this->email('Hi', 'Hi'), headersToIgnore: ['Message-ID']);

        $this->assertSame(TicketEmail::OPENED, $this->receive($source)?->result);
        $this->assertNull($this->receive($source));
        $this->assertNull($this->receive((string) preg_replace('/Message-ID: <[^@]+/', 'Message-ID: <other', $source)));
        $this->assertSame(1, Ticket::query()->count());
    }

    public function test_good_files_are_saved_and_bad_ones_are_named(): void
    {
        $email = $this->email('Files', 'See files');
        $email->attach('%PDF-1.4 invoice', 'invoice.pdf', 'application/pdf');
        $email->attach('<?php evil();', '../../shell.php', 'image/png');
        $email->attach('<script>', 'cat.png', 'image/png');
        $email->embed(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'logo.png', 'image/png');

        $this->receive($this->signed($email));

        $this->assertSame(['invoice.pdf'], TicketAttachment::query()->pluck('name')->all());
        $this->assertSame("See files\n\nFiles that could not be saved: shell.php, cat.png", Ticket::query()->sole()->replies[0]->message);
        $this->assertSame([], glob(storage_path('app/private/ticket-mail-*')));
    }

    public function test_an_html_email_is_kept_as_plain_text(): void
    {
        $email = $this->email('Hi', 'x')->text(null)->html('<style>p{}</style><p>First &lt;b&gt;</p><script>alert(1)</script><p>Second</p><blockquote>##- X -##<p>Old</p></blockquote>');
        $this->receive($this->signed($email));

        $this->assertSame("First <b>\nSecond", (string) preg_replace('/\s*\n\s*/', "\n", Ticket::query()->sole()->replies[0]->message));
    }

    public function test_a_client_cannot_flood_the_ticket_list(): void
    {
        for ($number = 1; $number <= 21; $number++) {
            $last = $this->receive($this->signed($this->email("Mail {$number}", 'Hi')));
        }

        $this->assertSame('limit', $last?->reason);
        $this->assertSame(20, Ticket::query()->count());
    }

    public function test_the_command_reads_only_new_emails_and_marks_those_it_used(): void
    {
        $this->setSettings(['tickets.mail_last_uid' => 5]);
        $this->mailbox->emails = [
            5 => $this->signed($this->email('Old', 'Old')),
            6 => $this->signed($this->email('New', 'New')),
            7 => $this->email('Spam', 'Spam', 'x@evil.test')->toString(),
            8 => 'not an email at all',
        ];
        $this->mailbox->sizes[9] = MailIntake::MAX_BYTES + 1;
        $this->mailbox->emails[9] = 'large';

        $this->artisan('nuvabill:ticket-mail')->assertSuccessful();

        $this->assertSame(['New'], Ticket::query()->pluck('subject')->all());
        $this->assertSame([6], $this->mailbox->read);
        $this->assertSame(9, setting('tickets.mail_last_uid'));
        $this->assertSame([null, 'unknown', 'unreadable', 'large'], TicketEmail::query()->orderBy('id')->pluck('reason')->all());

        $this->artisan('nuvabill:ticket-mail')->assertSuccessful();
        $this->assertSame(4, TicketEmail::query()->count());
    }

    public function test_an_email_that_stops_php_is_passed_over(): void
    {
        Cache::put('nuvabill.ticket-mail.trying', ['uid' => 1, 'tries' => 2]);
        $this->mailbox->emails = [1 => $this->signed($this->email('Bad', 'Bad')), 2 => $this->signed($this->email('Good', 'Good'))];

        $this->artisan('nuvabill:ticket-mail')->assertSuccessful();

        $this->assertSame(['Good'], Ticket::query()->pluck('subject')->all());
    }

    public function test_when_the_mail_server_numbers_emails_anew_none_is_lost_or_doubled(): void
    {
        $first = $this->signed($this->email('First', 'First'));
        $this->mailbox->emails = [40 => $first];
        $this->artisan('nuvabill:ticket-mail');

        $this->mailbox->validity = 2;
        $this->mailbox->emails = [1 => $first, 2 => $this->signed($this->email('Second', 'Second'))];
        $this->artisan('nuvabill:ticket-mail');

        $this->assertSame(['First', 'Second'], Ticket::query()->orderBy('id')->pluck('subject')->all());
    }

    public function test_a_long_backlog_in_a_renumbered_mailbox_is_read_but_older_emails_are_not(): void
    {
        $this->artisan('nuvabill:ticket-mail');
        $this->travel(3)->days();
        $old = $this->email('Before the mailbox was connected', 'Old')->date(now()->subDays(30));
        $this->mailbox->validity = 2;
        $this->mailbox->emails = [1 => $this->signed($old), 2 => $this->signed($this->email('Missed', 'Missed'))];

        foreach (range(3, 70) as $uid) {
            $this->mailbox->emails[$uid] = $this->email("Spam {$uid}", 'Spam', 'x@evil.test')->toString();
        }

        $this->artisan('nuvabill:ticket-mail');
        $this->artisan('nuvabill:ticket-mail');

        $this->assertSame(['Missed'], Ticket::query()->pluck('subject')->all());
        $this->assertSame(69, TicketEmail::query()->count());
    }

    public function test_a_renumbered_mailbox_goes_by_the_day_emails_were_received_when_the_server_kept_it(): void
    {
        $this->artisan('nuvabill:ticket-mail');
        $this->travel(3)->days();
        $wrongClock = $this->email('Sent with a wrong clock', 'Hi')->date(now()->subYears(2));
        $this->mailbox->validity = 2;
        $this->mailbox->emails = [
            1 => $this->signed($this->email('Before the mailbox was connected', 'Old')->date(now()->subDays(30))),
            2 => $this->signed($wrongClock),
        ];
        $this->mailbox->received = [1 => now()->subDays(30)->getTimestamp()];

        $this->artisan('nuvabill:ticket-mail');

        $this->assertSame(['Sent with a wrong clock'], Ticket::query()->pluck('subject')->all());
    }

    public function test_the_text_of_an_email_is_kept_when_its_files_cannot_be_saved(): void
    {
        // Another message of this client uses up the daily limit just before this one is saved.
        TicketReply::creating(function (TicketReply $reply): void {
            if ($reply->channel === 'email' && ! str_contains($reply->message, 'could not be saved')) {
                throw ValidationException::withMessages(['files' => 'You sent many files today.']);
            }
        });
        $email = $this->email('Limit', 'My site is down');
        $email->attach('%PDF-1.4 invoice', 'invoice.pdf', 'application/pdf');

        $this->assertSame(TicketEmail::OPENED, $this->receive($this->signed($email))?->result);
        $this->assertSame("My site is down\n\nFiles that could not be saved: invoice.pdf", Ticket::query()->sole()->replies()->sole()->message);

        // The disk is full.
        TicketReply::flushEventListeners();
        Storage::shouldReceive('disk')->andReturn($disk = Mockery::mock(Filesystem::class));
        $disk->shouldReceive('put')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(true);
        $email = $this->email('Disk', 'Still down');
        $email->attach('%PDF-1.4 invoice', 'invoice.pdf', 'application/pdf');

        $this->assertSame(TicketEmail::OPENED, $this->receive($this->signed($email))?->result);
        $this->assertSame("Still down\n\nFiles that could not be saved: invoice.pdf", Ticket::query()->where('subject', 'Disk')->sole()->replies()->sole()->message);
        $this->assertSame([], glob(storage_path('app/private/ticket-mail-*')));
    }

    public function test_the_email_log_goes_with_the_client_after_their_address_changed(): void
    {
        $this->receive($this->email('Not signed', 'Hi')->toString());
        $this->client->update(['email' => 'new@client.test']);
        $privacy = app(ClientPrivacy::class);

        $this->assertSame(['dana@client.test', 'Not signed', 'unconfirmed'], array_slice(array_values($privacy->export($this->client->fresh())['ticket_emails'][0]), 0, 3));

        $privacy->erase($this->client->fresh(), Admin::factory()->create());
        $this->assertSame(0, TicketEmail::query()->count());
    }

    public function test_staff_see_when_the_mailbox_stays_broken(): void
    {
        $this->signInAdmin();
        $this->mailbox->error = 'Login failed';
        $keys = fn (): array => array_column(AttentionList::items(), 'key');

        $this->artisan('nuvabill:ticket-mail')->assertFailed();
        $this->assertNotContains('tickets.mail', $keys());

        $this->travel(2)->hours();
        $this->artisan('nuvabill:ticket-mail')->assertFailed();
        $this->assertContains('tickets.mail', $keys());
        $this->get(route('admin.settings.tickets.edit'))->assertOk()->assertSee('Login failed');

        $this->mailbox->error = null;
        $this->artisan('nuvabill:ticket-mail')->assertSuccessful();
        $this->assertNotContains('tickets.mail', $keys());
    }

    public function test_connecting_a_mailbox_leaves_old_emails_alone(): void
    {
        $this->setSettings(['tickets.mail' => false, 'tickets.mail_password' => '']);
        $this->mailbox->emails = [77 => $this->signed($this->email('Old', 'Old'))];
        $this->signInAdmin();
        $form = ['address' => 'help@host.test', 'host' => 'mail.host.test', 'port' => 993, 'encryption' => 'ssl', 'username' => 'help@host.test', 'password' => 'pw', 'department' => TicketDepartment::query()->firstOrFail()->id];

        $this->mailbox->error = 'Login failed';
        $this->put(route('admin.settings.tickets.mailbox'), $form)->assertSessionHas('error');
        $this->assertFalse(Mailbox::isOn());

        $this->mailbox->error = null;
        $this->put(route('admin.settings.tickets.mailbox'), $form)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertTrue(Mailbox::isOn());
        $this->assertSame([77, 'pw'], [setting('tickets.mail_last_uid'), setting('tickets.mail_password')]);
        $this->assertDatabaseMissing('settings', ['key' => 'tickets.mail_password', 'value' => '"pw"']);

        // The saved password never goes to another server.
        $this->put(route('admin.settings.tickets.mailbox'), ['password' => '', 'host' => 'evil.test'] + $form)->assertSessionHasErrors('password');
        $this->get(route('admin.settings.tickets.edit'))->assertOk()->assertDontSee('value="pw"', false);

        $this->post(route('admin.settings.tickets.mailbox.check'))->assertSessionHas('status');
        $this->assertSame(0, Ticket::query()->count());

        $this->delete(route('admin.settings.tickets.mailbox.disconnect'));
        $this->assertFalse(Mailbox::isOn());
        $this->assertSame('', setting('tickets.mail_password'));
    }

    public function test_ticket_emails_stay_as_they_were_without_a_mailbox(): void
    {
        $this->setSettings(['tickets.mail' => false]);
        $this->openTicket();
        $email = $this->sentTo('dana@client.test')[0];

        $this->assertSame([], $email->getReplyTo());
        $this->assertStringNotContainsString('##-', (string) $email->getHtmlBody());
    }

    private function openTicket(): Ticket
    {
        return app(TicketDesk::class)->open($this->client, TicketDepartment::query()->firstOrFail(), 'Help', 'It is broken');
    }

    private function receive(string $source): ?TicketEmail
    {
        return app(MailIntake::class)->handle($source);
    }

    private function email(string $subject, string $text, string $from = 'dana@client.test'): Email
    {
        $email = (new Email)->from($from)->to(self::SUPPORT)->subject($subject)->text($text);
        $email->getHeaders()->addIdHeader('Message-ID', bin2hex(random_bytes(8)).'@mail.test');

        return $email;
    }

    /**
     * @param  list<string>  $headersToIgnore
     */
    private function signed(Email $email, string $domain = 'client.test', array $headersToIgnore = []): string
    {
        return (new DkimSigner((string) self::$privateKey, $domain, 'mail'))->sign($email, ['headers_to_ignore' => $headersToIgnore])->toString();
    }

    /**
     * @return list<Email>
     */
    private function sentTo(string $address): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn ($sent): Email => $sent->getOriginalMessage())
            ->filter(fn (Email $email): bool => $email->getTo()[0]->getAddress() === $address)
            ->values()->all();
    }
}

/**
 * A mailbox without a mail server.
 */
class FakeMailbox extends Mailbox
{
    /** @var array<int, string> */
    public array $emails = [];

    /** @var array<int, int> */
    public array $sizes = [];

    /** @var array<int, int> When each email was received; an email not listed was received now. */
    public array $received = [];

    /** @var list<int> */
    public array $read = [];

    public int $validity = 1;

    public ?string $error = null;

    public function open(array $server): array
    {
        if ($this->error !== null) {
            throw new RuntimeException($this->error);
        }

        return ['validity' => $this->validity, 'last' => $this->emails === [] ? 0 : max(array_keys($this->emails))];
    }

    public function after(int $uid, int $limit): array
    {
        return array_slice(array_values(array_filter(array_keys($this->emails), fn (int $found): bool => $found > $uid)), 0, $limit);
    }

    public function firstSentSince(DateTimeInterface $day): ?int
    {
        $dates = array_map(fn (string $source): int => preg_match('/^Date: (.+)$/m', $source, $match) === 1 ? (int) strtotime($match[1]) : 0, $this->emails);

        return array_key_first(array_filter($dates, fn (int $date): bool => $date >= $day->getTimestamp()));
    }

    public function firstReceivedSince(DateTimeInterface $day): ?int
    {
        return array_key_first(array_filter($this->emails, fn (int $uid): bool => ($this->received[$uid] ?? now()->getTimestamp()) >= $day->getTimestamp(), ARRAY_FILTER_USE_KEY));
    }

    public function size(int $uid): int
    {
        return $this->sizes[$uid] ?? strlen($this->emails[$uid]);
    }

    public function source(int $uid): string
    {
        return $this->emails[$uid];
    }

    public function markRead(int $uid): void
    {
        $this->read[] = $uid;
    }

    public function close(): void {}
}

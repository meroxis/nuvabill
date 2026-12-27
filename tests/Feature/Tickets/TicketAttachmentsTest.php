<?php

namespace Tests\Feature\Tickets;

use App\Mail\TemplatedMessage;
use App\Models\Admin;
use App\Models\ApiToken;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketDepartment;
use App\Support\ClientPrivacy;
use App\Support\TicketDesk;
use App\Tickets\Attachments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/**
 * Files on ticket messages: what is taken, who can open them, and that they never run.
 */
class TicketAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->client = Client::factory()->create();
        $this->ticket = Ticket::factory()->create(['client_id' => $this->client->id]);
    }

    public function test_a_client_opens_a_ticket_with_files_and_staff_open_them(): void
    {
        Mail::fake();

        $this->actingAs($this->client, 'web')->post(route('client.tickets.store'), [
            'department_id' => TicketDepartment::query()->firstOrFail()->id,
            'priority' => 'medium',
            'subject' => 'Error on my site',
            'message' => 'See the picture.',
            'files' => [UploadedFile::fake()->image('error page.png'), UploadedFile::fake()->createWithContent('error.log', 'PHP Fatal error')],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $ticket = Ticket::query()->where('subject', 'Error on my site')->firstOrFail();
        [$picture, $log] = TicketAttachment::query()->orderBy('id')->get()->all();
        $this->assertSame(['error page.png', 'error.log'], [$picture->name, $log->name]);
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => str_contains($mail->bodyHtml, 'error page.png, error.log'));

        $this->get(route('client.tickets.show', $ticket))->assertOk()->assertSee('error page.png')->assertSee(route('client.tickets.attachment', [$ticket, $log]));

        $this->actingAs(Admin::factory()->withPermissions(['support.manage'])->create(), 'admin');
        $this->get(route('admin.tickets.show', $ticket))->assertOk()->assertSee('error.log');
        $this->get(route('admin.tickets.attachment', [$ticket, $picture]))->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename="error page.png"');
        $response = $this->get(route('admin.tickets.attachment', [$ticket, $log]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('PHP Fatal error', $response->streamedContent());
    }

    public function test_staff_answer_with_a_file_and_the_client_opens_it(): void
    {
        $this->actingAs(Admin::factory()->withPermissions(['support.manage'])->create(), 'admin')
            ->post(route('admin.tickets.reply', $this->ticket), ['message' => 'Here is the guide.', 'status' => 'answered', 'files' => [UploadedFile::fake()->createWithContent('guide.pdf', '%PDF-1.4 guide')]])
            ->assertSessionHasNoErrors();

        $file = TicketAttachment::query()->sole();
        $this->actingAs($this->client, 'web')->get(route('client.tickets.attachment', [$this->ticket, $file]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_nobody_else_can_open_a_file(): void
    {
        $file = $this->attach('secret.txt', 'secret');
        $url = route('client.tickets.attachment', [$this->ticket, $file]);

        $this->get($url)->assertRedirect(route('client.login'));

        $other = Client::factory()->create();
        $otherTicket = Ticket::factory()->create(['client_id' => $other->id]);
        $this->actingAs($other, 'web')->get($url)->assertNotFound();
        // The other client's own ticket with this file's number does not open it either.
        $this->get(route('client.tickets.attachment', [$otherTicket, $file]))->assertNotFound();

        $this->actingAs(Admin::factory()->withPermissions(['billing.view'])->create(), 'admin')->get(route('admin.tickets.attachment', [$this->ticket, $file]))->assertForbidden();
        $this->actingAs(Admin::factory()->withPermissions(['support.manage'])->create(), 'admin')->get(route('admin.tickets.attachment', [$otherTicket, $file]))->assertNotFound();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badFiles(): array
    {
        return [
            'php' => ['shell.php', '<?php system($_GET["c"]);'],
            'html' => ['page.html', '<script>alert(1)</script>'],
            'svg' => ['logo.svg', '<svg onload="alert(1)"/>'],
            'exe' => ['invoice.pdf.exe', 'MZ'],
            'no ending' => ['README', 'text'],
            'web server settings' => ['.htaccess', 'AddType x y'],
            'html named as a picture' => ['cat.png', '<script>alert(1)</script>'],
            'program named as text' => ['notes.txt', "MZ\0\0program"],
            'text named as a pdf' => ['invoice.pdf', 'hello'],
            'empty' => ['empty.txt', ''],
            'hidden ending' => ["cat\u{202E}gnp.exe", 'MZ'],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_bad_files_are_turned_away(string $name, string $content): void
    {
        $this->actingAs($this->client, 'web')
            ->post(route('client.tickets.reply', $this->ticket), ['message' => 'Hi', 'files' => [UploadedFile::fake()->createWithContent($name, $content)]])
            ->assertSessionHasErrors('files.0');

        $this->assertSame(0, $this->ticket->replies()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_office_and_zip_files_are_taken(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document/>');
        $zip->close();

        foreach (['logs.zip', 'letter.docx'] as $name) {
            $this->assertNull(Attachments::problem($path, $name));
        }

        unlink($path);
    }

    public function test_limits_on_size_number_and_a_day(): void
    {
        $this->setSettings(['tickets.attachment_mb' => 1]);
        $this->actingAs($this->client, 'web');
        $send = fn (array $files) => $this->post(route('client.tickets.reply', $this->ticket), ['message' => 'Hi', 'files' => $files]);

        $send([UploadedFile::fake()->createWithContent('big.txt', str_repeat('a', 1024 * 1024 + 1))])->assertSessionHasErrors('files.0');
        $send(array_map(fn (int $n) => UploadedFile::fake()->createWithContent("{$n}.txt", 'a'), range(1, 6)))->assertSessionHasErrors('files');

        $this->attach('a.txt', 'a')->update(['size' => Attachments::CLIENT_BYTES_PER_DAY]);
        $send([UploadedFile::fake()->createWithContent('b.txt', 'b')])->assertSessionHasErrors('files');

        // Checked once more while saving, for replies that were all let in at the same moment.
        try {
            $this->attach('c.txt', 'c');
            $this->fail('The daily limit was passed.');
        } catch (ValidationException) {
            $this->assertSame(1, $this->ticket->replies()->whereHas('attachments')->count());
        }

        $this->travel(25)->hours();
        $send([UploadedFile::fake()->createWithContent('b.txt', 'b')])->assertSessionHasNoErrors();
    }

    public function test_file_names_and_places_on_disk_are_safe(): void
    {
        $file = $this->attach("../../public/évil\r\nX-Bad: 1\u{202E}\".txt", 'x');

        $this->assertSame('évilX-Bad: 1.txt', $file->name);
        $this->assertMatchesRegularExpression('#^ticket-attachments/'.$this->ticket->id.'/[A-Za-z0-9]{40}$#', $file->path);
        $this->actingAs($this->client, 'web')->get(route('client.tickets.attachment', [$this->ticket, $file]))->assertOk()->assertHeaderMissing('X-Bad');
        $this->assertLessThanOrEqual(121, mb_strlen(Attachments::cleanName(str_repeat('ű', 300).'.pdf')));
        $this->assertStringEndsWith('.pdf', Attachments::cleanName(str_repeat('ű', 300).'.pdf'));
        $this->assertSame('100% ready.txt', Attachments::cleanName('100% ready.txt'));
        $this->attach('100% ready.txt', 'x');
        $this->get(route('client.tickets.attachment', [$this->ticket, TicketAttachment::query()->latest('id')->first()]))->assertOk();
    }

    public function test_files_are_checked_again_when_they_are_taken_from_the_request(): void
    {
        $take = fn (UploadedFile ...$files): array => Attachments::fromRequest(Request::create('/', 'POST', [], [], ['files' => $files]));
        $refused = function (UploadedFile $file) use ($take): void {
            try {
                $take($file);
                $this->fail('The file was taken: '.$file->getClientOriginalName());
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('files', $exception->errors());
            }
        };

        $this->assertSame(['a.txt'], array_column($take(UploadedFile::fake()->createWithContent('a.txt', 'a')), 'name'));

        // A type that is not allowed, and content that is not what the name says.
        $refused(UploadedFile::fake()->createWithContent('a.exe', 'MZ'));
        $refused(UploadedFile::fake()->createWithContent('a.png', '<script>'));
        // An upload that did not finish.
        $refused(new UploadedFile(base_path('composer.json'), 'a.txt', 'text/plain', UPLOAD_ERR_PARTIAL, true));

        $this->expectException(ValidationException::class);
        $take(...array_map(fn (int $n) => UploadedFile::fake()->createWithContent("{$n}.txt", 'a'), range(1, Attachments::MAX_FILES + 1)));
    }

    public function test_files_can_be_switched_off(): void
    {
        $this->setSettings(['tickets.attachments' => false]);
        $this->actingAs($this->client, 'web');

        $this->get(route('client.tickets.create'))->assertOk()->assertDontSee('files[]', false);
        $this->post(route('client.tickets.reply', $this->ticket), ['message' => 'Hi', 'files' => [UploadedFile::fake()->image('a.png')]])->assertSessionHasNoErrors();
        $this->assertSame(0, TicketAttachment::query()->count());
    }

    public function test_the_demo_takes_no_files(): void
    {
        config(['nuvabill.demo' => true]);

        $this->assertFalse(Attachments::enabled());
    }

    public function test_the_api_lists_and_sends_files(): void
    {
        $file = $this->attach('log.txt', 'line');
        $admin = Admin::factory()->withPermissions(['support.manage'])->create();
        $token = ApiToken::issue($admin, 'Test', false)[1];

        $this->withToken($token)->getJson("/api/v1/tickets/{$this->ticket->number}")->assertOk()
            ->assertJsonPath('data.replies.0.attachments.0', ['id' => $file->id, 'name' => 'log.txt', 'type' => 'text/plain', 'size' => 4]);
        $this->assertSame('line', $this->withToken($token)->get("/api/v1/tickets/{$this->ticket->number}/attachments/{$file->id}")->assertOk()->streamedContent());
    }

    public function test_the_data_copy_names_the_files_and_erasing_the_client_deletes_them(): void
    {
        $file = $this->attach('passport.txt', 'x');
        $privacy = app(ClientPrivacy::class);

        $this->assertSame(['passport.txt'], $privacy->export($this->client->fresh())['tickets'][0]['messages'][0]['files']);

        $privacy->erase($this->client->fresh(), Admin::factory()->create());
        $this->assertSame(0, TicketAttachment::query()->count());
        Storage::disk('local')->assertMissing($file->path);
    }

    private function attach(string $name, string $content): TicketAttachment
    {
        $path = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($path, $content);
        app(TicketDesk::class)->replyAsClient($this->ticket, $this->client, 'Hi', [['name' => $name, 'path' => $path]]);
        unlink($path);

        return TicketAttachment::query()->latest('id')->firstOrFail();
    }
}

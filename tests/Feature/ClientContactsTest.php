<?php

namespace Tests\Feature;

use App\Billing\InvoicePdf;
use App\Billing\QuoteManager;
use App\Mail\TemplatedMessage;
use App\Mail\TemplateMailer;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\CreditNote;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Role;
use App\Support\ClientPrivacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Extra contacts of a client: who can manage them, and which emails they get copies of.
 */
class ClientContactsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function contact(Client $client, array $data = []): ClientContact
    {
        return $client->contacts()->create($data + ['name' => 'Sara', 'email' => 'sara@example.test', 'gets_billing' => true]);
    }

    public function test_a_client_adds_changes_and_removes_contacts(): void
    {
        $client = Client::factory()->create(['email' => 'raz@example.test']);
        $this->actingAs($client, 'web');

        $this->get(route('client.account.contacts.index'))->assertOk()->assertSee('No contacts yet.');
        $this->post(route('client.account.contacts.store'), ['name' => 'Sara', 'email' => ' Sara@Example.test ', 'gets_billing' => '1'])->assertSessionHasNoErrors();

        $contact = $client->contacts()->sole();
        $this->assertSame('sara@example.test', $contact->email);
        $this->assertTrue($contact->gets_billing);
        $this->assertFalse($contact->gets_support);
        // The client hears about it, in case it was someone else.
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo('raz@example.test') && str_contains($message->render(), 'sara@example.test'));

        // The same address twice, or the client's own, is refused.
        $this->post(route('client.account.contacts.store'), ['name' => 'Again', 'email' => 'SARA@example.test'])->assertSessionHasErrors('email');
        $this->post(route('client.account.contacts.store'), ['name' => 'Me', 'email' => 'Raz@example.test'])->assertSessionHasErrors('email');

        $this->get(route('client.account.contacts.index', ['edit' => $contact->id]))->assertOk()->assertSee('Edit Sara');
        $this->put(route('client.account.contacts.update', $contact), ['name' => 'Sara K', 'email' => 'sara@example.test', 'gets_billing' => '0', 'gets_support' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['Sara K', false, true], [$contact->fresh()->name, $contact->fresh()->gets_billing, $contact->fresh()->gets_support]);

        $this->delete(route('client.account.contacts.destroy', $contact))->assertRedirect();
        $this->assertSame(0, $client->contacts()->count());
    }

    public function test_contacts_of_another_client_stay_out_of_reach(): void
    {
        $contact = $this->contact(Client::factory()->create());
        $this->actingAs(Client::factory()->create(), 'web');

        $this->get(route('client.account.contacts.index', ['edit' => $contact->id]))->assertOk()->assertDontSee('sara@example.test');
        $this->put(route('client.account.contacts.update', $contact), ['name' => 'X', 'email' => 'x@example.test'])->assertNotFound();
        $this->delete(route('client.account.contacts.destroy', $contact))->assertNotFound();

        $this->signInAdmin();
        $this->delete(route('admin.clients.contacts.destroy', [Client::factory()->create(), $contact]))->assertNotFound();
        $this->assertNotNull($contact->fresh());
    }

    public function test_a_client_has_at_most_ten(): void
    {
        $client = Client::factory()->create();

        foreach (range(1, ClientContact::MAX_PER_CLIENT) as $number) {
            $this->contact($client, ['email' => "c{$number}@example.test"]);
        }

        $this->actingAs($client, 'web')->post(route('client.account.contacts.store'), ['name' => 'More', 'email' => 'more@example.test'])->assertSessionHasErrors('email');
        $this->assertSame(ClientContact::MAX_PER_CLIENT, $client->contacts()->count());
    }

    public function test_staff_need_permission_to_change_them(): void
    {
        $client = Client::factory()->create();
        $this->contact($client);

        $this->signInAdmin(Admin::factory()->create(['role_id' => Role::create(['name' => 'Viewer', 'permissions' => ['clients.view']])->id]));
        $this->get(route('admin.clients.show', $client))->assertOk()->assertSee('sara@example.test')->assertDontSee(route('admin.clients.contacts.index', $client));
        $this->get(route('admin.clients.contacts.index', $client))->assertForbidden();
        $this->post(route('admin.clients.contacts.store', $client), ['name' => 'B', 'email' => 'b@example.test'])->assertForbidden();

        $this->signInAdmin();
        $this->get(route('admin.clients.contacts.index', $client))->assertOk()->assertSee('sara@example.test');
        $this->post(route('admin.clients.contacts.store', $client), ['name' => 'B', 'email' => 'b@example.test'])->assertSessionHasNoErrors();
        $this->assertSame(2, $client->contacts()->count());
    }

    public function test_contacts_get_only_the_emails_chosen_for_them(): void
    {
        $client = Client::factory()->create(['email' => 'raz@example.test']);
        $this->contact($client, ['email' => 'billing@example.test']);
        $this->contact($client, ['email' => 'tech@example.test', 'gets_billing' => false, 'gets_services' => true, 'gets_support' => true]);
        $mailer = app(TemplateMailer::class);
        $keys = EmailTemplate::query()->where('key', 'not like', 'admin.%')->pluck('key');
        $got = ['billing@example.test' => [], 'tech@example.test' => []];

        foreach ($keys as $key) {
            Mail::fake();
            $mailer->send($key, $client);
            $this->assertCount(1, Mail::sent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo('raz@example.test')), $key);

            foreach (array_keys($got) as $email) {
                if (Mail::sent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo($email))->isNotEmpty()) {
                    $got[$email][] = $key;
                }
            }
        }

        // The late fee email is a billing email too, on versions that have it.
        $lateFee = $keys->intersect(['invoice.late_fee'])->values()->all();
        $this->assertEqualsCanonicalizing([...$lateFee, 'order.confirmation', 'invoice.created', 'invoice.credit_note', 'invoice.payment_received', 'invoice.autopay_upcoming', 'invoice.autopay_failed', 'invoice.reminder', 'payment.method_expiring', 'quote.sent'], $got['billing@example.test']);
        $this->assertEqualsCanonicalizing(['service.suspended', 'service.unsuspended', 'service.plan_changed', 'service.resources_changed', 'domain.registered', 'domain.transfer_started', 'domain.renewed', 'domain.expiring', 'ticket.opened', 'ticket.reply'], $got['tech@example.test']);
    }

    public function test_the_copy_says_why_and_brings_the_document(): void
    {
        $client = Client::factory()->create(['email' => 'raz@example.test', 'first_name' => 'Raz', 'last_name' => '<b>Azad</b>']);
        $this->contact($client);
        $invoice = Invoice::factory()->for($client)->create();
        $quote = Quote::factory()->for($client)->create(['number' => 'Q-0007']);
        $strangers = Invoice::factory()->create();
        $mailer = app(TemplateMailer::class);
        $copy = function (string $key, array $context) use ($mailer, $client): TemplatedMessage {
            Mail::fake();
            $mailer->send($key, $client, $context);
            $own = Mail::sent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo('raz@example.test'))->sole();
            $this->assertSame([], $own->attachments());
            $this->assertStringNotContainsString('This is a copy', $own->render());

            return Mail::sent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo('sara@example.test'))->sole();
        };

        $message = $copy('invoice.created', TemplateMailer::invoiceContext($invoice));
        $this->assertStringContainsString('This is a copy of an email to Raz &lt;b&gt;Azad&lt;/b&gt;.', $message->render());
        $this->assertSame([app(InvoicePdf::class)->filename($invoice)], array_keys($message->pdfs));
        $this->assertStringStartsWith('%PDF', array_values($message->pdfs)[0]);
        $this->assertCount(1, $message->attachments());

        $this->assertSame([app(InvoicePdf::class)->quoteFilename($quote)], array_keys($copy('quote.sent', QuoteManager::context($quote))->pdfs));

        // Never a document of someone else.
        $this->assertSame([], $copy('invoice.created', TemplateMailer::invoiceContext($strangers))->pdfs);
    }

    public function test_a_credit_note_copy_brings_the_credit_note(): void
    {
        $client = Client::factory()->create();
        $this->contact($client);
        $invoice = Invoice::factory()->for($client)->create();
        $note = CreditNote::query()->forceCreate(['client_id' => $client->id, 'invoice_id' => $invoice->id, 'number' => 'CN-0009', 'currency' => $invoice->currency, 'subtotal' => 100, 'tax' => 0, 'total' => 100, 'items' => [['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 100, 'total' => 100]], 'method' => CreditNote::METHOD_WALLET, 'issued_at' => now()]);

        app(TemplateMailer::class)->send('invoice.credit_note', $client, TemplateMailer::invoiceContext($invoice) + ['credit_note' => ['number' => $note->number]]);
        $message = Mail::sent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo('sara@example.test'))->sole();
        $this->assertSame(['credit-note-CN-0009.pdf'], array_keys($message->pdfs));
    }

    public function test_the_privacy_file_and_erasing_include_them(): void
    {
        $client = Client::factory()->create();
        $this->contact($client);
        $privacy = app(ClientPrivacy::class);

        $this->assertSame([['name' => 'Sara', 'email' => 'sara@example.test', 'phone' => null, 'gets' => ['billing']]], $privacy->export($client)['contacts']);

        $privacy->erase($client, Admin::factory()->create());
        $this->assertSame(0, ClientContact::query()->count());
    }
}

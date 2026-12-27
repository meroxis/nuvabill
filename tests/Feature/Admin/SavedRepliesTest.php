<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Client;
use App\Models\SavedReply;
use App\Models\Ticket;
use Database\Seeders\DefaultDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Saved replies: answers staff write once and insert into a ticket reply.
 */
class SavedRepliesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DefaultDataSeeder::class);
    }

    public function test_staff_add_change_and_delete_saved_replies(): void
    {
        $staff = Admin::factory()->withPermissions(['support.manage'])->create();

        $this->actingAs($staff, 'admin')
            ->post(route('admin.saved-replies.store'), ['title' => 'Nameservers', 'body' => 'Point your domain to ns1.example.com.'])
            ->assertRedirect();
        $reply = SavedReply::query()->where('title', 'Nameservers')->firstOrFail();

        $this->actingAs($staff, 'admin')->get(route('admin.saved-replies.index'))->assertOk()
            ->assertSee('Point your domain to ns1.example.com.')
            ->assertSee('{{ client.first_name }}');

        $this->actingAs($staff, 'admin')
            ->put(route('admin.saved-replies.update', $reply), ['title' => 'Nameservers', 'body' => 'Use ns1 and ns2.'])
            ->assertRedirect();
        $this->assertSame('Use ns1 and ns2.', $reply->fresh()->body);

        $this->actingAs($staff, 'admin')->delete(route('admin.saved-replies.destroy', $reply))->assertRedirect();
        $this->assertDatabaseMissing('saved_replies', ['id' => $reply->id]);
    }

    public function test_a_saved_reply_needs_a_title_and_a_text(): void
    {
        $this->actingAs(Admin::factory()->withPermissions(['support.manage'])->create(), 'admin')
            ->post(route('admin.saved-replies.store'), ['title' => '', 'body' => ''])
            ->assertSessionHasErrors(['title', 'body']);

        $this->assertDatabaseCount('saved_replies', 0);
    }

    public function test_staff_without_support_rights_cannot_open_or_change_saved_replies(): void
    {
        $staff = Admin::factory()->withPermissions(['billing.view'])->create();
        $reply = SavedReply::create(['title' => 'Refunds', 'body' => 'We refund within 30 days.']);

        $this->actingAs($staff, 'admin')->get(route('admin.saved-replies.index'))->assertForbidden();
        $this->actingAs($staff, 'admin')->post(route('admin.saved-replies.store'), ['title' => 'A', 'body' => 'B'])->assertForbidden();
        $this->actingAs($staff, 'admin')->delete(route('admin.saved-replies.destroy', $reply))->assertForbidden();
        $this->assertDatabaseCount('saved_replies', 1);
    }

    public function test_the_ticket_page_offers_saved_replies_filled_in_for_that_ticket(): void
    {
        $staff = Admin::factory()->withPermissions(['support.manage'])->create(['name' => 'Sara Support']);
        $client = Client::factory()->create(['first_name' => 'Dana', 'last_name' => 'Karim']);
        $ticket = Ticket::factory()->create(['client_id' => $client->id, 'subject' => 'My site is down']);
        SavedReply::create(['title' => 'Looking into it', 'body' => "Hi {{ client.first_name }},\n\nWe are checking ticket #{{ticket.number}} now. {{ not.a.placeholder }}\n\n{{ staff.name }}"]);

        $this->actingAs($staff, 'admin')
            ->get(route('admin.tickets.show', $ticket))
            ->assertOk()
            ->assertSee('Insert a saved reply')
            ->assertSee('Looking into it')
            ->assertSee('Hi Dana,')
            ->assertSee('We are checking ticket #'.$ticket->number.' now. {{ not.a.placeholder }}')
            ->assertSee('Sara Support');
    }

    public function test_the_ticket_page_has_no_menu_while_there_are_no_saved_replies(): void
    {
        $ticket = Ticket::factory()->create();

        $this->actingAs(Admin::factory()->withPermissions(['support.manage'])->create(), 'admin')
            ->get(route('admin.tickets.show', $ticket))
            ->assertOk()
            ->assertDontSee('Insert a saved reply');
    }

    public function test_a_client_name_with_markup_stays_text_in_the_menu(): void
    {
        $client = Client::factory()->create(['first_name' => '<script>alert(1)</script>']);
        $ticket = Ticket::factory()->create(['client_id' => $client->id]);
        SavedReply::create(['title' => 'Hello', 'body' => 'Hi {{ client.first_name }}']);

        $this->actingAs(Admin::factory()->withPermissions(['support.manage'])->create(), 'admin')
            ->get(route('admin.tickets.show', $ticket))
            ->assertOk()
            ->assertDontSee('data-text="Hi <script>', false)
            ->assertSee('data-text="Hi &lt;script&gt;alert(1)&lt;/script&gt;"', false);
    }
}

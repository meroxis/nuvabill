<?php

namespace Tests\Feature\Auth;

use App\Auth\EmailConfirmation;
use App\Mail\TemplatedMessage;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * New clients confirm their email address. Clients who were there before are never asked or kept out.
 */
class EmailConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function signUp(array $data = []): Client
    {
        $this->post(route('client.register'), $data + [
            'first_name' => 'Raz', 'last_name' => 'Azad', 'email' => 'raz@example.test', 'country' => 'IQ',
            'password' => 'long-password', 'password_confirmation' => 'long-password',
        ])->assertRedirect(route('client.dashboard'));

        return Client::query()->latest('id')->firstOrFail();
    }

    private function linksSentTo(string $email): int
    {
        return Mail::sent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => $message->hasTo($email) && str_contains($message->render(), 'client/confirm-email/'))->count();
    }

    public function test_a_new_client_is_reminded_and_confirms_with_the_link(): void
    {
        $client = $this->signUp();
        $this->assertTrue($client->must_confirm_email);
        $this->assertSame(1, $this->linksSentTo('raz@example.test'));

        $this->get(route('client.dashboard'))->assertOk()->assertSee('Confirm your email address');
        $this->get(route('client.services.index'))->assertOk();

        $this->get(app(EmailConfirmation::class)->link($client))->assertRedirect(route('client.dashboard'))->assertSessionHas('status');
        $this->assertNotNull($client->fresh()->email_verified_at);
        $this->actingAs($client->fresh(), 'web')->get(route('client.dashboard'))->assertOk()->assertDontSee('Confirm your email address');
    }

    public function test_a_name_cannot_add_a_link_to_the_email(): void
    {
        $this->signUp(['first_name' => '[Win](https://evil.test)']);

        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $message): bool => str_contains($message->render(), 'client/confirm-email/') && ! str_contains($message->render(), 'href="https://evil.test'));
    }

    public function test_required_keeps_new_clients_out_but_lets_them_pay_and_fix_their_address(): void
    {
        $this->setSettings(['security.client_email_confirmation' => 'required']);
        $client = $this->signUp();

        foreach (['client.dashboard', 'client.services.index', 'client.tickets.create'] as $page) {
            $this->get(route($page))->assertRedirect(route('client.email.notice'));
        }

        foreach (['client.email.notice', 'client.invoices.index', 'client.account.edit'] as $page) {
            $this->get(route($page))->assertOk();
        }

        // The corrected address gets a link of its own, and the old link stops working.
        $old = app(EmailConfirmation::class)->link($client);
        $this->put(route('client.account.update'), [
            'first_name' => 'Raz', 'last_name' => 'Azad', 'email' => 'right@example.test', 'country' => 'IQ', 'details_current_password' => 'long-password',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->linksSentTo('right@example.test'));
        $this->get($old)->assertRedirect(route('client.email.notice'))->assertSessionHas('error');

        $this->get(app(EmailConfirmation::class)->link($client->fresh()))->assertRedirect(route('client.dashboard'));
        $this->get(route('client.dashboard'))->assertOk();
    }

    public function test_clients_who_were_there_before_are_never_kept_out(): void
    {
        $this->setSettings(['security.client_email_confirmation' => 'required']);
        $client = Client::factory()->create(['email_verified_at' => null])->fresh();
        $this->assertFalse($client->must_confirm_email);

        $this->actingAs($client, 'web');
        $this->get(route('client.dashboard'))->assertOk()->assertDontSee('Confirm your email address');
        $this->get(route('client.services.index'))->assertOk();
        // They can still confirm it when they want to.
        $this->get(route('client.account.edit'))->assertOk()->assertSee('Your email address is not confirmed yet.');

        // Also not after they change their address themselves.
        $client->update(['email' => 'moved@example.test']);
        $this->get(route('client.services.index'))->assertOk();
    }

    public function test_clients_staff_add_are_not_asked(): void
    {
        $this->setSettings(['security.client_email_confirmation' => 'required']);
        $this->signInAdmin();
        $this->post(route('admin.clients.store'), ['first_name' => 'New', 'last_name' => 'Client', 'email' => 'new@example.test', 'status' => 'active'])->assertSessionHasNoErrors();

        $this->assertFalse(Client::query()->where('email', 'new@example.test')->firstOrFail()->must_confirm_email);
    }

    public function test_the_link_only_works_for_its_own_signed_in_client(): void
    {
        $client = $this->signUp();
        $link = app(EmailConfirmation::class)->link($client);

        // Signed out, as for a mail scanner or someone whose address was typed by another person.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get($link)->assertRedirect(route('client.login'));

        $this->actingAs(Client::factory()->create(), 'web')->get($link)->assertSessionHas('error');
        $this->assertNull($client->fresh()->email_verified_at);

        $this->flushSession();
        $this->actingAs($client, 'web');
        $this->get($link.'0')->assertSessionHas('error');
        $this->travel(4)->days();
        $this->get($link)->assertSessionHas('error');
        $this->assertNull($client->fresh()->email_verified_at);
    }

    public function test_a_new_link_waits_a_minute(): void
    {
        $this->signUp();
        $this->post(route('client.email.send'))->assertSessionHas('error');
        $this->travel(61)->seconds();
        $this->post(route('client.email.send'))->assertSessionHas('status');
        $this->assertSame(2, $this->linksSentTo('raz@example.test'));
    }

    public function test_off_asks_nobody(): void
    {
        $this->setSettings(['security.client_email_confirmation' => 'off']);
        $this->assertFalse($this->signUp()->must_confirm_email);
        $this->assertSame(0, $this->linksSentTo('raz@example.test'));
    }

    public function test_staff_choose_how_strict_it_is_and_can_let_a_client_in(): void
    {
        $this->signInAdmin();
        $this->get(route('admin.settings.security.edit'))->assertOk()->assertSee('Email confirmation');
        $save = ['staff_two_factor' => 'optional', 'client_two_factor' => 'off', 'captcha_provider' => 'off'];
        $this->put(route('admin.settings.security.update'), $save + ['client_email_confirmation' => 'maybe'])->assertSessionHasErrors('client_email_confirmation');
        $this->put(route('admin.settings.security.update'), $save + ['client_email_confirmation' => 'required'])->assertSessionHasNoErrors();
        $this->assertSame('required', EmailConfirmation::mode());

        $client = Client::factory()->create(['email_verified_at' => null]);
        $client->forceFill(['must_confirm_email' => true])->save();
        $this->get(route('admin.clients.show', $client))->assertOk()->assertSee('Not confirmed yet');
        $this->delete(route('admin.clients.email-confirmation.destroy', $client))->assertSessionHas('status');

        $this->assertFalse(EmailConfirmation::blocks($client->fresh()));
        $this->assertNull($client->fresh()->email_verified_at);
    }
}

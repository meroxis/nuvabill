<?php

namespace Tests\Feature\Auth;

use App\Auth\ViewAsClient;
use App\Enums\ClientStatus;
use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Role;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff view the client area as a client: only with the permission, only to look, with a bar on every
 * page, and never longer than they may.
 */
class ViewAsClientTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $permissions = ['clients.view', ViewAsClient::PERMISSION]): Admin
    {
        return $this->signInAdmin(Admin::factory()->create([
            'role_id' => Role::create(['name' => 'Desk '.uniqid(), 'permissions' => $permissions])->id,
        ]));
    }

    /**
     * Every request in a test shares one app, while real requests start fresh: forget the client the
     * last request was shown as. The session, with the view, stays.
     */
    private function nextRequest(): static
    {
        $this->app['auth']->guard('web')->forgetUser();

        return $this;
    }

    public function test_it_needs_its_own_permission(): void
    {
        $client = Client::factory()->create();

        $this->staff(['clients.view', 'clients.manage', 'support.manage']);
        $this->get(route('admin.clients.show', $client))->assertOk()->assertDontSee('View as client');
        $this->post(route('admin.clients.view-as', $client))->assertForbidden();
        $this->nextRequest()->get(route('client.dashboard'))->assertRedirect(route('client.login'));

        $this->staff();
        $this->get(route('admin.clients.show', $client))->assertOk()->assertSee('View as client');
        $this->post(route('admin.clients.view-as', $client))->assertRedirect(route('client.dashboard'));
    }

    public function test_guests_and_clients_cannot_start_it(): void
    {
        [$client, $other] = Client::factory()->count(2)->create();

        $this->post(route('admin.clients.view-as', $client))->assertRedirect(route('admin.login'));
        $this->actingAs($other, 'web')->post(route('admin.clients.view-as', $client))->assertRedirect(route('admin.login'));
    }

    public function test_staff_see_the_clients_pages_with_a_bar_and_go_back(): void
    {
        $client = Client::factory()->create(['first_name' => 'Raz', 'last_name' => '<b>Azad</b>']);
        $admin = $this->staff();
        $lastLogin = $client->last_login_at;

        $this->post(route('admin.clients.view-as', $client));

        foreach (['client.dashboard', 'client.invoices.index', 'client.account.edit', 'store.index'] as $page) {
            $this->nextRequest()->get(route($page))->assertOk()
                ->assertSee('id="view-as-client"', false)
                ->assertSee('Raz &lt;b&gt;Azad&lt;/b&gt;', false)
                ->assertDontSee('<b>Azad</b>', false)
                ->assertSee(route('admin.clients.view-as.stop'), false);
        }

        // The admin area works as usual meanwhile, without the bar.
        $this->nextRequest()->get(route('admin.clients.show', $client))->assertOk()->assertDontSee('id="view-as-client"', false);

        $this->nextRequest()->post(route('admin.clients.view-as.stop'))->assertRedirect(route('admin.clients.show', $client));
        $this->nextRequest()->get(route('client.dashboard'))->assertRedirect(route('client.login'));
        $this->nextRequest()->get(route('admin.clients.show', $client))->assertOk();

        $log = ActivityLog::query()->where('client_id', $client->id)->orderBy('id')->get();
        $this->assertSame(['client.view_started', 'client.view_ended'], $log->pluck('action')->all());
        $this->assertSame(['admin', 'admin'], $log->pluck('actor_type')->all());
        $this->assertSame([$admin->id, $admin->id], $log->pluck('actor_id')->map(fn ($id) => (int) $id)->all());
        $this->assertEquals($lastLogin, $client->fresh()->last_login_at);
    }

    public function test_nothing_can_be_changed_or_downloaded(): void
    {
        $client = Client::factory()->create(['first_name' => 'Raz', 'language' => null]);
        $this->staff(['*']);
        $this->post(route('admin.clients.view-as', $client));

        foreach ([
            ['put', route('client.account.update'), ['first_name' => 'Changed']],
            ['put', route('client.account.password'), ['password' => 'new-password', 'password_confirmation' => 'new-password']],
            ['post', route('client.tickets.store'), ['subject' => 'Hi']],
            ['post', route('client.wallet.store'), ['amount' => 10]],
            ['post', route('language.update'), ['locale' => 'de']],
            ['post', route('checkout.store'), []],
            ['post', route('client.account.contacts.store'), ['name' => 'Eve', 'email' => 'eve@example.test']],
            ['get', route('client.account.data'), null],
        ] as [$method, $url, $data]) {
            $response = $data === null ? $this->nextRequest()->get($url) : $this->nextRequest()->{$method}($url, $data);
            $response->assertRedirect(route('client.dashboard'))->assertSessionHas('error');
        }

        $this->nextRequest()->postJson(route('client.tickets.store'), [])->assertForbidden();

        $fresh = $client->fresh();
        $this->assertSame('Raz', $fresh->first_name);
        $this->assertSame($client->getAuthPassword(), $fresh->getAuthPassword());
        $this->assertNull($fresh->language);
        $this->assertSame(0, $client->tickets()->count());
        $this->assertSame(0, $client->contacts()->count());
    }

    public function test_the_control_panel_password_is_not_shown(): void
    {
        $service = Service::factory()->create(['username' => 'razweb', 'password' => 'panel-secret-1']);
        $this->actingAs($service->client, 'web')->get(route('client.services.show', $service))->assertOk()->assertSee('panel-secret-1');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->staff();
        $this->post(route('admin.clients.view-as', $service->client));
        $this->nextRequest()->get(route('client.services.show', $service))->assertOk()->assertSee('razweb')->assertDontSee('panel-secret-1');
        $this->assertSame('panel-secret-1', $service->fresh()->password);
    }

    public function test_it_ends_when_staff_may_not_do_it_anymore(): void
    {
        $client = Client::factory()->create();
        $ends = [
            'permission taken away' => fn (Admin $admin) => $admin->role->update(['permissions' => ['clients.view']]),
            'account turned off' => fn (Admin $admin) => $admin->update(['is_active' => false]),
            'new staff password' => fn (Admin $admin) => $admin->update(['password' => 'another-password']),
            'client closed' => fn (Admin $admin) => $client->update(['status' => ClientStatus::Closed]),
            'an hour later' => fn (Admin $admin) => $this->travel(ViewAsClient::MINUTES + 1)->minutes(),
        ];

        foreach ($ends as $why => $end) {
            $client->update(['status' => ClientStatus::Active]);
            $admin = $this->staff();
            $this->post(route('admin.clients.view-as', $client));
            $this->nextRequest()->get(route('client.dashboard'))->assertOk();

            $end($admin);
            $this->actingAs($admin->fresh(), 'admin');
            $this->nextRequest()->get(route('client.dashboard'))->assertRedirect(route('client.login'));
            $this->assertSame('client.view_ended', ActivityLog::query()->latest('id')->value('action'), $why);
            $this->travelBack();
        }
    }

    public function test_signing_out_of_the_admin_area_ends_it(): void
    {
        $client = Client::factory()->create();
        $this->staff();
        $this->post(route('admin.clients.view-as', $client));
        $this->nextRequest()->post(route('admin.logout'));
        $this->nextRequest()->get(route('client.dashboard'))->assertRedirect(route('client.login'));
    }

    public function test_the_themes_own_sign_out_button_goes_back_to_the_admin_area(): void
    {
        $client = Client::factory()->create();
        $this->staff();
        $this->post(route('admin.clients.view-as', $client));

        $this->nextRequest()->post(route('client.logout'))->assertRedirect(route('admin.clients.show', $client));
        $this->nextRequest()->get(route('admin.clients.show', $client))->assertOk();
        $this->nextRequest()->get(route('client.dashboard'))->assertRedirect(route('client.login'));
    }

    public function test_a_new_client_password_does_not_sign_staff_out(): void
    {
        $client = Client::factory()->create();
        $this->staff();
        $this->post(route('admin.clients.view-as', $client));
        $this->nextRequest()->get(route('client.dashboard'))->assertOk();

        $client->update(['password' => 'brand-new-password']);
        $this->nextRequest()->get(route('client.dashboard'))->assertOk();
        $this->nextRequest()->get(route('admin.clients.show', $client))->assertOk();
    }

    public function test_closed_clients_and_required_two_factor(): void
    {
        $closed = Client::factory()->create(['status' => ClientStatus::Closed]);
        $this->staff();
        $this->get(route('admin.clients.show', $closed))->assertOk()->assertDontSee('View as client');
        $this->post(route('admin.clients.view-as', $closed))->assertSessionHas('error');

        // What the client has to set up first does not keep staff from looking.
        $this->setSettings(['security.client_two_factor' => 'required', 'security.client_email_confirmation' => 'required']);
        $client = Client::factory()->create();
        $client->forceFill(['must_confirm_email' => true])->save();
        $this->post(route('admin.clients.view-as', $client));
        $this->nextRequest()->get(route('client.services.index'))->assertOk();
    }
}

<?php

namespace Tests\Feature\Billing;

use App\Automation\DailyAutomation;
use App\Billing\InvoiceManager;
use App\Billing\PaymentRecorder;
use App\Billing\RenewalGenerator;
use App\Billing\ServiceCancellations;
use App\Enums\CancellationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ServiceStatus;
use App\Mail\TemplatedMessage;
use App\Models\Admin;
use App\Models\CancellationRequest;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Support\AttentionList;
use App\Support\ClientPrivacy;
use App\Support\Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Clients asking to cancel a service: billing stops at once, only staff end the service, and a
 * request that is withdrawn or declined puts the renewal back.
 */
class ServiceCancellationTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-10 10:00'));
        $this->setSettings(['company.email' => 'team@host.test']);

        $this->service = Service::factory()->create([
            'client_id' => Client::factory()->create(['currency' => 'USD'])->id,
            'product_id' => Product::factory()->priced(1000)->create(['name' => 'Starter'])->id,
            'next_due_date' => '2026-10-16',
            'domain' => 'shop.example.net',
        ]);
    }

    public function test_a_client_asks_to_cancel_at_the_end_of_the_period_and_the_renewal_stops(): void
    {
        Mail::fake();
        $renewal = $this->renew();
        $this->actingAs($this->service->client);

        $this->get(route('client.services.show', $this->service))->assertOk()->assertSee('Cancel this service');
        $this->get(route('client.services.cancel', $this->service))->assertOk()->assertSee('At the end of the paid period, 16 Oct 2026');
        $this->ask('period_end', 'Too expensive')->assertRedirect(route('client.services.show', $this->service));

        $request = CancellationRequest::query()->sole();
        $this->assertSame(CancellationStatus::Open, $request->status);
        $this->assertSame('2026-10-16', $request->ends_on->toDateString());
        $this->assertSame(ServiceStatus::Active, $this->service->fresh()->status, 'Only staff end a service.');
        $this->assertSame(InvoiceStatus::Cancelled, $renewal->fresh()->status);
        $this->get(route('client.services.show', $this->service))->assertSee('It ends on 16 Oct 2026')->assertDontSee('Cancel this service');

        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => $mail->hasTo($this->service->client->email) && str_contains($mail->subjectLine, 'We got your request to cancel Starter'));
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => $mail->hasTo('team@host.test') && str_contains($mail->subjectLine, 'wants to cancel Starter'));

        // Nothing is billed, suspended or ended by itself, also long after the end date.
        foreach (['2026-10-16', '2026-12-20'] as $day) {
            $this->travelTo(Carbon::parse($day.' 03:00'));
            app(DailyAutomation::class)->run();
        }

        $this->assertSame(0, Invoice::query()->where('status', InvoiceStatus::Unpaid)->count());
        $this->assertSame(ServiceStatus::Active, $this->service->fresh()->status);
    }

    public function test_the_lists_say_the_service_ends_instead_of_renews(): void
    {
        $this->actingAs($this->service->client);
        $this->get(route('client.services.index'))->assertSee('Renews 16 Oct 2026');

        $this->ask('period_end');
        $this->get(route('client.services.index'))->assertOk()->assertSee('Ends 16 Oct 2026')->assertDontSee('Renews 16 Oct 2026');
        $this->get(route('client.dashboard'))->assertOk()->assertSee('Ends 16 Oct 2026');

        $this->delete(route('client.services.cancel.destroy', $this->service));
        $this->get(route('client.services.index'))->assertSee('Renews 16 Oct 2026');

        $this->ask('now');
        $this->get(route('client.services.index'))->assertSee('Cancellation requested')->assertDontSee('Renews 16 Oct 2026');
        $this->get(route('client.dashboard'))->assertSee('Cancellation requested');
    }

    public function test_the_next_automatic_payments_leave_out_a_service_being_cancelled(): void
    {
        $client = $this->service->client;
        $client->forceFill(['auto_pay' => true])->save();
        PaymentMethod::query()->create([
            'client_id' => $client->id, 'gateway' => 'stripe', 'type' => PaymentMethod::TYPE_CARD, 'reference' => 'pm_visa',
            'customer_reference' => 'cus_raz', 'brand' => 'visa', 'last4' => '4242', 'expires_month' => 8, 'expires_year' => 2028, 'is_default' => true,
        ]);
        $this->enableGateway('stripe', ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_test']);
        $this->setSettings(['billing.autopay' => true]);
        $this->actingAs($client);

        $this->get(route('client.account.payment-methods'))->assertOk()->assertSee('renews 16 Oct 2026');

        $this->openRequest('period_end');
        $this->get(route('client.account.payment-methods'))->assertOk()->assertSee('Next automatic payments')->assertDontSee('renews 16 Oct 2026');
    }

    public function test_a_second_request_and_other_clients_are_refused(): void
    {
        $this->actingAs($this->service->client);
        $this->ask('now');
        $this->ask('period_end')->assertSessionHas('error');
        $this->assertSame(1, CancellationRequest::query()->count());

        $this->actingAs(Client::factory()->create());
        $this->get(route('client.services.cancel', $this->service))->assertNotFound();
        $this->ask('now')->assertNotFound();
        $this->delete(route('client.services.cancel.destroy', $this->service))->assertNotFound();
        $this->assertSame(CancellationStatus::Open, CancellationRequest::query()->sole()->status);
    }

    public function test_an_overdue_service_can_only_be_cancelled_now_and_its_bill_stays(): void
    {
        $renewal = $this->renew();
        $this->travelTo(Carbon::parse('2026-10-18 10:00'));
        $this->actingAs($this->service->client);

        $this->get(route('client.services.cancel', $this->service))->assertOk()->assertDontSee('At the end of the paid period');
        $this->ask('period_end')->assertSessionHas('error');
        $this->ask('now')->assertSessionHas('status');

        $this->assertSame(InvoiceStatus::Unpaid, $renewal->fresh()->status);
    }

    public function test_an_invoice_that_bills_other_things_is_kept_and_shown_to_staff(): void
    {
        $other = Service::factory()->create(['client_id' => $this->service->client_id, 'next_due_date' => '2026-10-16']);
        $renewal = $this->renew();
        $this->assertGreaterThan(1, $renewal->items()->distinct()->count('service_id'));

        $this->actingAs($this->service->client);
        $this->ask('period_end');
        $this->assertSame(InvoiceStatus::Unpaid, $renewal->fresh()->status);

        $this->signInAdmin();
        $this->get(route('admin.services.show', $this->service))->assertOk()->assertSee('These unpaid invoices also bill other things')->assertSee($renewal->displayNumber());

        // Paying it anyway pays for the next period, and the end moves with it.
        app(PaymentRecorder::class)->record($renewal->fresh(), $renewal->total, 'banktransfer');
        $this->assertSame('2026-11-16', CancellationRequest::query()->sole()->ends_on->toDateString());
        $this->assertSame('2026-11-16', $other->fresh()->next_due_date->toDateString());
    }

    public function test_taking_the_request_back_renews_the_service_again(): void
    {
        $this->renew();
        $this->actingAs($this->service->client);
        $this->ask('period_end');

        $this->delete(route('client.services.cancel.destroy', $this->service))->assertSessionHas('status');
        $this->assertSame(CancellationStatus::Withdrawn, CancellationRequest::query()->sole()->status);
        $this->delete(route('client.services.cancel.destroy', $this->service))->assertSessionHas('error');

        $this->assertSame('2026-10-16', $this->renew()->due_at->toDateString());
    }

    public function test_a_late_change_of_mind_is_due_today_and_does_not_suspend_the_same_night(): void
    {
        $this->setSettings(['automation.suspend_days' => 5]);
        $this->actingAs($this->service->client);
        $this->ask('period_end');

        $this->travelTo(Carbon::parse('2026-11-01 09:00'));
        $this->delete(route('client.services.cancel.destroy', $this->service));
        app(DailyAutomation::class)->run();

        $invoice = Invoice::query()->where('status', InvoiceStatus::Unpaid)->sole();
        $this->assertSame('2026-11-01', $invoice->due_at->toDateString());
        $this->assertSame('2026-10-16', $invoice->items()->where('type', InvoiceItem::TYPE_SERVICE)->sole()->period_start->toDateString());
        $this->assertSame(ServiceStatus::Active, $this->service->fresh()->status);
    }

    public function test_staff_confirm_and_the_request_comes_back_on_its_day(): void
    {
        $request = $this->openRequest('period_end');
        $this->signInAdmin();

        $this->assertContains('services.cancellations', array_column(AttentionList::items(), 'key'));
        $this->get(route('admin.cancellations.index'))->assertOk()->assertSee('shop.example.net');
        $this->get(route('admin.services.index'))->assertOk()->assertSee('Cancellation requests');
        $this->get(route('admin.settings.edit'))->assertOk()->assertSee('Clients can ask to cancel a service');
        $this->post(route('admin.cancellations.confirm', $request))->assertSessionHas('status');

        $this->assertSame(CancellationStatus::Confirmed, $request->fresh()->status);
        $this->assertNotContains('services.cancellations', array_column(AttentionList::items(), 'key'));
        $this->get(route('admin.cancellations.index', ['show' => 'planned']))->assertSee('shop.example.net');

        $this->travelTo(Carbon::parse('2026-10-16 08:00'));
        $this->assertContains('services.cancellations', array_column(AttentionList::items(), 'key'));
    }

    public function test_staff_end_the_service_and_cancel_its_unpaid_invoice(): void
    {
        $renewal = $this->renew();
        $this->travelTo(Carbon::parse('2026-10-18 10:00'));
        $request = $this->openRequest('now');
        Mail::fake();
        $admin = Admin::factory()->create();
        $this->signInAdmin($admin);

        $this->get(route('admin.services.show', $this->service))->assertOk()->assertSee('Also cancel its unpaid invoices: '.$renewal->displayNumber());
        $this->post(route('admin.cancellations.terminate', $request), ['cancel_invoices' => '1'])->assertSessionHas('status');

        $this->assertSame(ServiceStatus::Terminated, $this->service->fresh()->status);
        $this->assertSame(InvoiceStatus::Cancelled, $renewal->fresh()->status);
        $this->assertSame(CancellationStatus::Completed, $request->fresh()->status);
        $this->assertSame($admin->id, $request->fresh()->admin_id);
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => str_contains($mail->subjectLine, 'Starter is cancelled'));

        $this->post(route('admin.cancellations.terminate', $request))->assertSessionHas('error');
    }

    public function test_a_request_taken_back_never_ends_the_service(): void
    {
        $request = $this->openRequest('now');
        app(ServiceCancellations::class)->withdraw($request);
        $this->signInAdmin();

        $this->post(route('admin.cancellations.terminate', $request))->assertSessionHas('error');
        $this->post(route('admin.cancellations.confirm', $request))->assertSessionHas('error');
        $this->assertSame(ServiceStatus::Active, $this->service->fresh()->status);
    }

    public function test_staff_decline_with_a_message(): void
    {
        $request = $this->openRequest('now');
        Mail::fake();
        $this->signInAdmin();

        $this->post(route('admin.cancellations.decline', $request), [])->assertSessionHasErrors('staff_reply');
        $this->post(route('admin.cancellations.decline', $request), ['staff_reply' => 'Your contract runs until May.'])->assertSessionHas('status');

        $this->assertSame(CancellationStatus::Declined, $request->fresh()->status);
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => str_contains($mail->subjectLine, 'About your request to cancel Starter'));
        $this->actingAs($this->service->client, 'web');
        $this->get(route('client.services.cancel', $this->service))->assertOk()->assertSee('Your contract runs until May.')->assertSee('Ask to cancel');
        $this->assertNotNull($this->renew());
    }

    public function test_staff_without_the_permission_and_the_demo_are_kept_out(): void
    {
        $request = $this->openRequest('now');
        $this->signInAdmin(Admin::factory()->withPermissions(['support.manage'])->create());

        $this->get(route('admin.cancellations.index'))->assertForbidden();
        $this->post(route('admin.cancellations.terminate', $request))->assertForbidden();
        $this->assertNotContains('services.cancellations', array_column(AttentionList::items(), 'key'));
        $this->assertContains('admin.cancellations.terminate', Demo::LOCKED_ROUTES);
    }

    public function test_the_setting_turns_it_off_but_an_open_request_can_still_be_taken_back(): void
    {
        $this->setSettings(['billing.cancellations' => false]);
        $this->actingAs($this->service->client);

        $this->get(route('client.services.show', $this->service))->assertOk()->assertDontSee('Cancel this service');
        $this->get(route('client.services.cancel', $this->service))->assertNotFound();
        $this->ask('now')->assertNotFound();

        $this->setSettings(['billing.cancellations' => true]);
        $this->ask('now');
        $this->setSettings(['billing.cancellations' => false]);
        $this->get(route('client.services.cancel', $this->service))->assertOk()->assertSee('Keep this service');
        $this->delete(route('client.services.cancel.destroy', $this->service))->assertSessionHas('status');
    }

    public function test_the_reason_is_in_the_privacy_export_and_goes_when_the_client_is_erased(): void
    {
        $request = $this->openRequest('now', 'Moving abroad');
        $privacy = app(ClientPrivacy::class);
        $client = $this->service->client;

        $this->assertSame('Moving abroad', $privacy->export($client)['services'][0]['cancellation_requests'][0]['reason']);

        $this->service->update(['status' => ServiceStatus::Terminated]);
        $privacy->erase($client->fresh(), Admin::factory()->create());
        $this->assertNull($request->fresh()->reason);
    }

    public function test_a_payment_on_its_way_keeps_the_renewal_invoice(): void
    {
        $renewal = $this->renew();
        $renewal->forceFill(['autopay_retry_at' => now()->addDay()])->save();

        $this->openRequest('period_end');

        $this->assertSame(InvoiceStatus::Unpaid, $renewal->fresh()->status);
    }

    public function test_an_invoice_for_something_else_is_not_cancelled_by_the_request(): void
    {
        $invoice = app(InvoiceManager::class)->create($this->service->client, [[
            'type' => InvoiceItem::TYPE_SERVICE,
            'description' => 'Setup work',
            'amount' => 5000,
            'service_id' => $this->service->id,
        ]]);

        $this->openRequest('period_end');

        $this->assertSame(InvoiceStatus::Unpaid, $invoice->fresh()->status);
    }

    private function ask(string $timing, ?string $reason = null)
    {
        return $this->from(route('client.services.cancel', $this->service))
            ->post(route('client.services.cancel.store', $this->service), ['timing' => $timing, 'reason' => $reason]);
    }

    private function openRequest(string $timing, ?string $reason = null): CancellationRequest
    {
        return app(ServiceCancellations::class)->request($this->service, $timing, $reason);
    }

    private function renew(): ?Invoice
    {
        app(RenewalGenerator::class)->generate();

        return Invoice::query()->where('status', InvoiceStatus::Unpaid)->latest('id')->first();
    }
}

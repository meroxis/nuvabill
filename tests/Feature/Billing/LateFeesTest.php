<?php

namespace Tests\Feature\Billing;

use App\Automation\DailyAutomation;
use App\Billing\LateFees;
use App\Billing\PaymentRecorder;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Mail\TemplatedMessage;
use App\Models\Admin;
use App\Models\Automation;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The late fee setting: off by default, one fee per invoice, and nothing on older debts, on orders
 * nobody confirmed or on an invoice whose payment may still arrive.
 */
class LateFeesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->setSettings(['billing.currency' => 'USD', 'automation.reminder_days' => [], 'automation.suspend_days' => 0]);
    }

    public function test_no_fee_is_added_until_staff_turn_it_on(): void
    {
        $invoice = $this->lateInvoice(30);

        $this->assertSame(0, app(DailyAutomation::class)->run()['late_fees']);
        $this->assertSame(10000, $invoice->fresh()->total);
    }

    public function test_a_percent_fee_is_added_once_and_the_client_is_told(): void
    {
        $this->turnOn('percent', '5');
        $invoice = $this->lateInvoice(7);
        $early = $this->lateInvoice(6);

        $this->assertSame(1, app(DailyAutomation::class)->run()['late_fees']);
        $this->assertSame(0, app(DailyAutomation::class)->run()['late_fees']);

        $invoice->refresh();
        $this->assertSame([10500, 10500, 0], [$invoice->total, $invoice->subtotal, $invoice->tax]);
        $this->assertSame(500, $invoice->items()->where('type', 'late_fee')->sole()->amount);
        $this->assertSame(10000, $early->fresh()->total);
        Mail::assertSent(TemplatedMessage::class, 1);
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => $mail->hasTo($invoice->client->email)
            && str_contains($mail->subjectLine, 'late fee') && str_contains($mail->htmlBody ?? $mail->render(), '$105'));
    }

    public function test_the_percent_is_of_what_is_left_to_pay(): void
    {
        $this->turnOn('percent', '10');
        $invoice = $this->lateInvoice(7);
        app(PaymentRecorder::class)->record($invoice, 4000, 'banktransfer');

        app(DailyAutomation::class)->run();

        $this->assertSame(10600, $invoice->fresh()->total);
    }

    public function test_a_fixed_fee_has_no_tax_and_follows_the_invoice_currency(): void
    {
        $this->turnOn('fixed', '4.50');
        $this->setSettings(['currency.rates' => ['EUR' => 0.5]]);
        $taxed = $this->lateInvoice(8, ['tax_rate' => 2000, 'tax_name' => 'VAT', 'tax' => 2000, 'total' => 12000], taxed: true);
        $euro = $this->lateInvoice(8, ['currency' => 'EUR']);
        $unknown = $this->lateInvoice(8, ['currency' => 'GBP']);

        app(DailyAutomation::class)->run();

        $this->assertSame([2000, 12450], [$taxed->fresh()->tax, $taxed->fresh()->total]);
        $this->assertSame(10225, $euro->fresh()->total);
        $this->assertSame(10000, $unknown->fresh()->total, 'No exchange rate, no fee.');
    }

    public function test_the_reminder_due_the_same_night_is_not_sent_as_well(): void
    {
        $this->turnOn('fixed', '5');
        $this->setSettings(['automation.reminder_days' => [7]]);
        $invoice = $this->lateInvoice(7);

        app(DailyAutomation::class)->run();
        app(DailyAutomation::class)->run();

        $this->assertSame(1, $invoice->fresh()->reminder_count);
        Mail::assertSent(TemplatedMessage::class, 1);
    }

    public function test_invoices_due_before_it_was_turned_on_get_no_fee(): void
    {
        $this->turnOn('fixed', '5', from: today()->subDays(10)->toDateString());
        $old = $this->lateInvoice(11);
        $new = $this->lateInvoice(10);

        app(DailyAutomation::class)->run();

        $this->assertSame([10000, 10500], [$old->fresh()->total, $new->fresh()->total]);
    }

    public function test_invoices_that_are_no_debt_or_may_be_paid_right_now_get_no_fee(): void
    {
        $this->turnOn('fixed', '5');
        $this->setSettings(['orders.cancel_unpaid_days' => 0]);
        $topUp = $this->lateInvoice(9, type: 'credit');
        $upgrade = $this->lateInvoice(9, type: 'plan_change');
        $charging = $this->lateInvoice(9);
        $charging->forceFill(['autopay_retry_at' => now()->addDays(2)])->save();
        $orderInvoice = $this->lateInvoice(9);
        Order::factory()->create(['client_id' => $orderInvoice->client_id, 'invoice_id' => $orderInvoice->id, 'status' => OrderStatus::Pending]);
        $mismatch = $this->lateInvoice(9, ['total' => 9000]);

        $this->assertSame(0, app(DailyAutomation::class)->run()['late_fees']);
        $this->assertSame([10000, 10000, 10000, 10000, 9000], collect([$topUp, $upgrade, $charging, $orderInvoice, $mismatch])->map(fn (Invoice $invoice): int => $invoice->fresh()->total)->all());
    }

    public function test_an_invoice_with_a_fee_from_an_automation_gets_no_second_one(): void
    {
        $this->turnOn('fixed', '5');
        $invoice = $this->lateInvoice(9);
        $this->addFee($invoice, 100);

        $this->assertSame(0, app(DailyAutomation::class)->run()['late_fees']);
        $this->assertSame(10100, $invoice->fresh()->total);
    }

    public function test_staff_take_a_fee_off_and_it_does_not_come_back(): void
    {
        $this->turnOn('fixed', '5');
        $invoice = $this->lateInvoice(9);
        app(DailyAutomation::class)->run();
        $this->signInAdmin(Admin::factory()->create());

        $remove = route('admin.invoices.late-fee.destroy', [$invoice, $invoice->items()->where('type', 'late_fee')->sole()]);
        $this->get(route('admin.invoices.show', $invoice))->assertOk()->assertSee($remove);
        $this->delete($remove)->assertSessionHas('status');
        app(DailyAutomation::class)->run();

        $this->assertSame(10000, $invoice->fresh()->total);
        $this->delete($remove)->assertSessionHas('error');
    }

    public function test_taking_one_fee_off_leaves_the_others_and_every_other_line(): void
    {
        $invoice = $this->lateInvoice(9);
        [$first, $second] = [$this->addFee($invoice, 100), $this->addFee($invoice, 250)];
        $elsewhere = $this->addFee($this->lateInvoice(9), 300);
        $this->signInAdmin(Admin::factory()->create());

        $this->delete(route('admin.invoices.late-fee.destroy', [$invoice, $first]))->assertSessionHas('status');
        $this->delete(route('admin.invoices.late-fee.destroy', [$invoice, $elsewhere]))->assertSessionHas('error');
        $this->delete(route('admin.invoices.late-fee.destroy', [$invoice, $invoice->items()->where('type', 'manual')->sole()]))->assertSessionHas('error');

        $this->assertSame(10250, $invoice->fresh()->total);
        $this->assertModelExists($second);
        $this->assertModelExists($elsewhere);
    }

    public function test_a_fee_an_automation_adds_while_the_nightly_run_works_is_the_only_one(): void
    {
        $this->turnOn('fixed', '5');
        $invoice = $this->lateInvoice(9);
        $added = false;
        // The run has just picked the invoice when the automation adds its fee.
        Invoice::retrieved(function (Invoice $picked) use (&$added): void {
            if (! $added) {
                $added = true;
                $this->addFee(Invoice::query()->findOrFail($picked->id), 100);
            }
        });

        $this->assertSame(0, app(LateFees::class)->run(CarbonImmutable::today())['added']);
        $this->assertTrue($added);
        $this->assertSame(10100, $invoice->fresh()->total);
    }

    public function test_an_invoice_paid_without_the_fee_is_settled_when_the_fee_is_taken_off(): void
    {
        $this->turnOn('fixed', '5');
        $invoice = $this->lateInvoice(9);
        app(DailyAutomation::class)->run();
        app(PaymentRecorder::class)->record($invoice, 10200, 'banktransfer');
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->fresh()->status);
        $this->signInAdmin(Admin::factory()->create());

        $this->delete(route('admin.invoices.late-fee.destroy', [$invoice, $invoice->items()->where('type', 'late_fee')->sole()]))->assertSessionHas('status');

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->paid_at);
        $this->assertSame(200, $invoice->client->fresh()->credit, 'What was paid beyond the total goes into the wallet.');
    }

    public function test_the_settings_page_turns_fees_on_from_today_and_off_again(): void
    {
        $this->signInAdmin(Admin::factory()->create());
        $this->get(route('admin.settings.edit'))->assertOk()->assertSee('No late fee')->assertDontSee('adds a fee too');

        $this->put(route('admin.settings.update'), $this->form(['late_fee' => 'percent', 'late_fee_amount' => '101', 'late_fee_days' => '5']))->assertSessionHasErrors('late_fee_amount');
        $this->put(route('admin.settings.update'), $this->form(['late_fee' => 'percent', 'late_fee_amount' => '2.5', 'late_fee_days' => '5']))->assertSessionHasNoErrors();
        $this->assertSame(['percent', '2.5', 5, today()->toDateString()], $this->saved());

        // A later change keeps the first day, and a form without the fields changes nothing.
        $this->travel(3)->days();
        $this->put(route('admin.settings.update'), $this->form(['late_fee' => 'fixed', 'late_fee_amount' => '7', 'late_fee_days' => '4']))->assertSessionHasNoErrors();
        $this->put(route('admin.settings.update'), $this->form())->assertSessionHasNoErrors();
        $this->assertSame(['fixed', '7', 4, today()->subDays(3)->toDateString()], $this->saved());

        Automation::create(['name' => 'My fees', 'trigger' => 'invoice.overdue', 'trigger_days' => 7, 'conditions' => [], 'steps' => [['type' => 'add_fee', 'config' => []]], 'is_active' => true]);
        $this->get(route('admin.settings.edit'))->assertSee('My fees');

        $this->put(route('admin.settings.update'), $this->form(['late_fee' => 'off']))->assertSessionHasNoErrors();
        $this->assertSame(['off', '7', 4, null], $this->saved());
    }

    private function addFee(Invoice $invoice, int $amount): InvoiceItem
    {
        $item = $invoice->items()->create(['type' => 'late_fee', 'description' => 'Fee', 'amount' => $amount, 'taxed' => false]);
        $invoice->recalculate();
        $invoice->save();

        return $item;
    }

    /**
     * @return list<mixed>
     */
    private function saved(): array
    {
        return [setting('billing.late_fee'), setting('billing.late_fee_amount'), setting('billing.late_fee_days'), setting('billing.late_fee_from')];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function form(array $extra = []): array
    {
        return $extra + [
            'company_name' => 'Acme Hosting', 'company_email' => 'billing@acme.test', 'currency' => 'USD',
            'renewal_days_before' => 7, 'payment_terms_days' => 7, 'suspend_days' => 3, 'terminate_days' => 0,
            'accent' => '#0B7A70', 'theme' => 'nova', 'locale_default' => 'en',
        ];
    }

    private function turnOn(string $kind, string $amount, ?string $from = null): void
    {
        $this->setSettings([
            'billing.late_fee' => $kind,
            'billing.late_fee_amount' => $amount,
            'billing.late_fee_days' => 7,
            'billing.late_fee_from' => $from ?? today()->subYear()->toDateString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lateInvoice(int $days, array $attributes = [], string $type = 'manual', bool $taxed = false): Invoice
    {
        $invoice = Invoice::factory()->create($attributes + [
            'client_id' => Client::factory()->create(['currency' => $attributes['currency'] ?? 'USD'])->id,
            'currency' => 'USD', 'subtotal' => 10000, 'total' => 10000, 'due_at' => today()->subDays($days),
        ]);
        $invoice->items()->create(['type' => $type, 'description' => 'Work', 'amount' => 10000, 'taxed' => $taxed]);

        return $invoice;
    }
}

<?php

namespace App\Billing;

use App\Automations\Steps\AddFee;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Mail\TemplateMailer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Support\Activity;
use App\Support\Locales;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Late fees (Settings → General → Automation): one fee on an invoice still unpaid a set number of
 * days after it was due, a percent of what is left to pay or a fixed amount. Off until staff turn
 * it on, and only for invoices due on or after that day, so older debts never grow by surprise.
 *
 * An invoice gets this fee once: late_fee_at is set when it is added and stays when staff take the
 * fee off again. An invoice that already has a fee from an automation (AddFee) gets no second one.
 */
class LateFees
{
    public const KINDS = ['off', 'percent', 'fixed'];

    /**
     * Invoices that sell something the client does not have yet. Not paying them stops the order or
     * the change, or adds nothing to the wallet; there is no debt to charge a fee on.
     */
    private const TYPES_WITHOUT_FEE = [InvoiceItem::TYPE_CREDIT, InvoiceItem::TYPE_PLAN_CHANGE, InvoiceItem::TYPE_RESOURCE_CHANGE];

    public function __construct(private ExchangeRates $rates, private TemplateMailer $mailer, private PaymentRecorder $payments) {}

    public function isOn(): bool
    {
        return in_array(setting('billing.late_fee'), ['percent', 'fixed'], true) && (float) setting('billing.late_fee_amount') > 0;
    }

    /**
     * Add the fee to every invoice that is late enough, and email each client the new amount.
     *
     * @return array{added: int, emailed: list<int>} "emailed" has the invoices whose client was just written to.
     */
    public function run(CarbonImmutable $today): array
    {
        $result = ['added' => 0, 'emailed' => []];
        $from = rescue(fn (): ?CarbonImmutable => filled(setting('billing.late_fee_from')) ? CarbonImmutable::parse((string) setting('billing.late_fee_from')) : null, null, false);

        // Without a readable starting day nothing is charged, rather than too much.
        if (! $this->isOn() || $from === null) {
            return $result;
        }

        $this->late($today, $from)->lazyById()->each(function (Invoice $invoice) use (&$result): void {
            // One invoice that breaks is reported, and the others still get their fee.
            try {
                $fee = $this->add($invoice);

                if ($fee === 0) {
                    return;
                }

                $result['added']++;
                $invoice->refresh();

                if ($this->mailer->send('invoice.late_fee', $invoice->client, TemplateMailer::invoiceContext($invoice) + ['late_fee' => money($fee, $invoice->currency)])) {
                    $result['emailed'][] = $invoice->id;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        return $result;
    }

    /**
     * Take one late fee off an unpaid invoice; automations may have added others, which stay. When what was paid already covers the rest, the
     * invoice becomes paid. Returns false when there is no such fee to take off, or a payment for the
     * whole amount may be on its way.
     */
    public function remove(Invoice $invoice, int $itemId): bool
    {
        $removed = DB::transaction(function () use ($invoice, $itemId): bool {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status !== InvoiceStatus::Unpaid || $locked->autopay_pending !== null
                || $locked->items()->whereKey($itemId)->where('type', AddFee::ITEM_TYPE)->delete() === 0) {
                return false;
            }

            $locked->recalculate();
            // Kept or set, so the next nightly run does not add the fee again.
            $locked->late_fee_at ??= now();
            $locked->save();

            return true;
        });

        $invoice->refresh();

        if ($removed) {
            Activity::log('invoice.late_fee_removed', "Late fee removed from invoice {$invoice->displayNumber()}", $invoice);
            $this->payments->settleCovered($invoice);
        }

        return $removed;
    }

    /**
     * @return Builder<Invoice>
     */
    private function late(CarbonImmutable $today, CarbonImmutable $from): Builder
    {
        return Invoice::query()
            ->with('client')
            ->where('status', InvoiceStatus::Unpaid)
            ->whereNull('late_fee_at')
            ->whereColumn('amount_paid', '<', 'total')
            ->whereDate('due_at', '>=', $from)
            ->whereDate('due_at', '<=', $today->subDays(max(1, (int) setting('billing.late_fee_days'))))
            ->whereDoesntHave('items', fn (Builder $query) => $query->whereIn('type', [AddFee::ITEM_TYPE, ...self::TYPES_WITHOUT_FEE]))
            ->whereNotIn('id', Order::query()->select('invoice_id')->whereNotNull('invoice_id')->where('status', OrderStatus::Pending));
    }

    /**
     * Add the fee with the invoice locked the way a payment locks it, so a payment arriving now
     * either lands first or finds the new total. Returns the fee in minor units, 0 when none was added.
     */
    private function add(Invoice $invoice): int
    {
        $fee = DB::transaction(function () use ($invoice): int {
            $locked = Invoice::query()->with('client')->lockForUpdate()->findOrFail($invoice->id);

            // A payment for the amount before the fee may still arrive: the next run looks again.
            if (! $locked->isPayable() || $locked->late_fee_at !== null || PaymentUnderway::on($locked)) {
                return 0;
            }

            // An automation may have added its fee since this invoice was picked.
            if ($locked->items()->where('type', AddFee::ITEM_TYPE)->exists()) {
                return 0;
            }

            $fee = $this->feeFor($locked);
            $total = $locked->total;
            $locked->recalculate();

            // An imported invoice whose lines do not add up to its total would change by more than the fee.
            if ($fee <= 0 || $locked->total !== $total) {
                return 0;
            }

            $locked->items()->create([
                'type' => AddFee::ITEM_TYPE,
                'description' => Locales::in(Locales::forPdf(Locales::forClient($locked->client)), fn (): string => __('Late payment fee')),
                'amount' => $fee,
                'taxed' => false,
            ]);
            $locked->recalculate();
            $locked->late_fee_at = now();
            $locked->save();

            return $fee;
        });

        if ($fee > 0) {
            Activity::log('invoice.fee_added', 'Late fee of '.money($fee, $invoice->currency)." added to invoice {$invoice->displayNumber()}", $invoice);
        }

        return $fee;
    }

    /**
     * The fee in minor units of the invoice's currency. A fixed amount is in the site's currency;
     * for an invoice in another one it is converted, and without an exchange rate there is no fee.
     */
    private function feeFor(Invoice $invoice): int
    {
        $amount = (string) setting('billing.late_fee_amount');

        if (setting('billing.late_fee') === 'percent') {
            return (int) round($invoice->balance() * (float) $amount / 100);
        }

        $fixed = Money::toMinor($amount);
        $currency = (string) setting('billing.currency');

        return $invoice->currency === $currency ? $fixed : (int) $this->rates->convert($fixed, $currency, $invoice->currency);
    }
}

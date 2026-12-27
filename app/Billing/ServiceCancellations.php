<?php

namespace App\Billing;

use App\Enums\CancellationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ServiceStatus;
use App\Events\CancellationRequested;
use App\Mail\TemplateMailer;
use App\Models\Admin;
use App\Models\CancellationRequest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Support\Activity;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Clients asking to cancel a service, now or at the end of the period they paid for.
 *
 * A request never ends a service or removes anything from a server: staff do that. What it does at
 * once is stop the billing: no new renewal invoice is made while a request is live (see
 * RenewalGenerator), and a renewal invoice that is not due yet is cancelled, so no saved card is
 * charged for a period the client does not want. When the request is withdrawn or declined, the
 * next daily run invoices the renewal again.
 */
class ServiceCancellations
{
    /**
     * Statuses of a service that has ended.
     */
    public const ENDED = [ServiceStatus::Terminated, ServiceStatus::Cancelled, ServiceStatus::Fraud];

    public function __construct(
        private InvoiceManager $invoices,
        private TemplateMailer $mailer,
    ) {}

    /**
     * Whether clients may ask (Settings → General → Billing). Requests already made stay.
     */
    public function enabled(): bool
    {
        return (bool) setting('billing.cancellations');
    }

    public function liveFor(Service $service): ?CancellationRequest
    {
        return CancellationRequest::query()->live()->where('service_id', $service->id)->latest('id')->first();
    }

    public function canRequest(Service $service): bool
    {
        return in_array($service->status, [ServiceStatus::Active, ServiceStatus::Suspended], true);
    }

    /**
     * Whether the service has paid days left to end after. One that never renews, or whose renewal
     * is overdue, can only be cancelled now.
     */
    public function hasPeriodEnd(Service $service): bool
    {
        return $service->billing_cycle->isRecurring() && $service->next_due_date !== null && $service->next_due_date->gte(today());
    }

    /**
     * @throws RuntimeException When the service cannot be cancelled this way; the message is for the client.
     */
    public function request(Service $service, string $timing, ?string $reason = null): CancellationRequest
    {
        $cancellation = DB::transaction(function () use ($service, $timing, $reason): CancellationRequest {
            // Locked, so a double click makes one request.
            $locked = Service::query()->lockForUpdate()->findOrFail($service->id);

            if (! $this->canRequest($locked)) {
                throw new RuntimeException(__('Only active or suspended services can be cancelled here. Open a ticket if you need help.'));
            }

            if ($this->liveFor($locked) !== null) {
                throw new RuntimeException(__('You already asked to cancel this service.'));
            }

            $atPeriodEnd = $timing === CancellationRequest::WHEN_PERIOD_END;

            if ($atPeriodEnd && ! $this->hasPeriodEnd($locked)) {
                throw new RuntimeException(__('This service has no paid days left, so it can only be cancelled now.'));
            }

            return CancellationRequest::create([
                'service_id' => $locked->id,
                'client_id' => $locked->client_id,
                'timing' => $atPeriodEnd ? CancellationRequest::WHEN_PERIOD_END : CancellationRequest::WHEN_NOW,
                'ends_on' => $atPeriodEnd ? $locked->next_due_date : null,
                'reason' => filled($reason) ? trim((string) $reason) : null,
                'status' => CancellationStatus::Open,
            ]);
        });

        $service->refresh();
        $this->stopRenewalInvoices($service);

        Activity::log('service.cancel_requested', "Client asked to cancel service #{$service->id} ({$service->label()})".($cancellation->ends_on !== null ? ' on '.$cancellation->ends_on->toDateString() : ' now'), $service, $service->client);
        $this->mailer->send('service.cancel_requested', $service->client, $this->context($cancellation));
        $this->mailer->sendToStaff('admin.cancel_requested', $this->context($cancellation, Locales::default()) + ['admin_url' => route('admin.services.show', $service)]);

        CancellationRequested::dispatch($cancellation);

        return $cancellation;
    }

    /**
     * The client changed their mind: the service goes on and renews as before.
     */
    public function withdraw(CancellationRequest $cancellation): bool
    {
        if (! $this->close($cancellation, CancellationStatus::Withdrawn)) {
            return false;
        }

        Activity::log('service.cancel_withdrawn', "Client keeps service #{$cancellation->service_id}: cancellation request withdrawn", $cancellation->service, $cancellation->client);

        return true;
    }

    /**
     * Staff have seen a request for the end of the period. It comes back to them on that day.
     */
    public function confirm(CancellationRequest $cancellation, Admin $admin): bool
    {
        $confirmed = $cancellation->isAtPeriodEnd() && CancellationRequest::query()->whereKey($cancellation->id)
            ->where('status', CancellationStatus::Open)
            ->update(['status' => CancellationStatus::Confirmed, 'admin_id' => $admin->id, 'handled_at' => now()]) === 1;

        $cancellation->refresh();

        if ($confirmed) {
            Activity::log('service.cancel_confirmed', "Cancellation of service #{$cancellation->service_id} on {$cancellation->ends_on?->toDateString()} confirmed", $cancellation->service);
        }

        return $confirmed;
    }

    /**
     * Staff keep the service running, and tell the client why.
     */
    public function decline(CancellationRequest $cancellation, Admin $admin, string $reply): bool
    {
        if (! $this->close($cancellation, CancellationStatus::Declined, $admin, $reply)) {
            return false;
        }

        Activity::log('service.cancel_declined', "Cancellation of service #{$cancellation->service_id} declined", $cancellation->service);
        $this->mailer->send('service.cancel_declined', $cancellation->client, $this->context($cancellation));

        return true;
    }

    /**
     * The service ended, by staff or in any other way: its live request is done.
     */
    public function complete(Service $service): void
    {
        $cancellation = $this->liveFor($service);
        $admin = auth('admin')->user();

        if ($cancellation === null || ! $this->close($cancellation, CancellationStatus::Completed, $admin instanceof Admin ? $admin : null)) {
            return;
        }

        // After the transaction around the service, so no email goes out for a change that is undone.
        DB::afterCommit(fn () => rescue(fn () => $this->mailer->send('service.cancelled', $cancellation->client, $this->context($cancellation))));
    }

    /**
     * The paid period moved (a renewal was paid, or staff changed the due date).
     */
    public function moveEnd(Service $service): void
    {
        CancellationRequest::query()->live()
            ->where('service_id', $service->id)
            ->where('timing', CancellationRequest::WHEN_PERIOD_END)
            ->update(['ends_on' => $service->next_due_date->toDateString()]);
    }

    /**
     * Unpaid invoices with this service on them. "own" bill nothing else and have no payment on
     * them or on its way, so they can be cancelled with the service; "other" need staff.
     *
     * @return array{own: Collection<int, Invoice>, other: Collection<int, Invoice>}
     */
    public function unpaidInvoices(Service $service): array
    {
        [$own, $other] = Invoice::query()
            ->with('items')
            ->where('status', InvoiceStatus::Unpaid)
            ->whereHas('items', fn (Builder $query) => $query->where('service_id', $service->id))
            ->orderBy('id')
            ->get()
            ->partition(fn (Invoice $invoice): bool => $this->isOwn($invoice, $service));

        return ['own' => $own->values(), 'other' => $other->values()];
    }

    /**
     * Cancel the unpaid invoices that bill only this service. Returns how many.
     */
    public function cancelOwnInvoices(Service $service): int
    {
        return $this->unpaidInvoices($service)['own']
            ->filter(fn (Invoice $invoice): bool => $this->cancelInvoice($invoice, $service))
            ->count();
    }

    /**
     * When a renewal invoice is due. A renewal that waited behind a request which was withdrawn or
     * declined after the due date is due today, so the client is not suspended the same night.
     */
    public function renewalDueDate(Service $service, CarbonImmutable $today): CarbonImmutable
    {
        $due = $service->next_due_date;

        return $due->lt($today) && CancellationRequest::query()
            ->where('service_id', $service->id)
            ->whereIn('status', [CancellationStatus::Withdrawn, CancellationStatus::Declined])
            ->where('handled_at', '>=', $due)
            ->exists() ? $today : $due;
    }

    /**
     * Renewal invoices that are not due yet are cancelled with the request. An overdue one stays:
     * asking to cancel is no way around a bill.
     */
    private function stopRenewalInvoices(Service $service): void
    {
        $this->unpaidInvoices($service)['own']
            ->filter(fn (Invoice $invoice): bool => $service->next_due_date !== null
                && $invoice->due_at->gte(today())
                && $invoice->items->contains(fn (InvoiceItem $item): bool => $item->type === InvoiceItem::TYPE_SERVICE
                    && $item->billing_key !== null && $item->period_start?->gte($service->next_due_date) === true))
            ->each(fn (Invoice $invoice) => $this->cancelInvoice($invoice, $service));
    }

    /**
     * Checked again under a lock, so a payment that just arrived keeps its invoice.
     */
    private function cancelInvoice(Invoice $invoice, Service $service): bool
    {
        return DB::transaction(function () use ($invoice, $service): bool {
            $locked = Invoice::query()->with('items')->lockForUpdate()->find($invoice->id);

            return $locked !== null
                && $locked->status === InvoiceStatus::Unpaid
                && $this->isOwn($locked, $service)
                && $this->invoices->cancel($locked)->status === InvoiceStatus::Cancelled;
        });
    }

    private function isOwn(Invoice $invoice, Service $service): bool
    {
        return $invoice->amount_paid === 0
            && $invoice->items->every(fn (InvoiceItem $item): bool => $item->service_id === $service->id)
            && ! PaymentUnderway::on($invoice);
    }

    /**
     * Only a live request is closed, in one update, so two people cannot both handle it.
     */
    private function close(CancellationRequest $cancellation, CancellationStatus $status, ?Admin $admin = null, ?string $reply = null): bool
    {
        $closed = CancellationRequest::query()->live()->whereKey($cancellation->id)
            ->update(['status' => $status, 'handled_at' => now()]
                + ($admin !== null ? ['admin_id' => $admin->id] : [])
                + ($reply !== null ? ['staff_reply' => $reply] : [])) === 1;

        $cancellation->refresh();

        return $closed;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(CancellationRequest $cancellation, ?string $locale = null): array
    {
        $service = $cancellation->service;

        return TemplateMailer::serviceContext($service) + [
            'cancellation' => [
                'service' => $service->label(),
                'when' => Locales::in($locale ?? Locales::forClient($service->client), fn (): string => $cancellation->whenLabel()),
                'reason' => (string) $cancellation->reason,
                'reply' => (string) $cancellation->staff_reply,
            ],
        ];
    }
}

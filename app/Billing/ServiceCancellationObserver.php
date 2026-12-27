<?php

namespace App\Billing;

use App\Models\Service;

/**
 * Keeps a client's cancellation request in step with its service, whatever changed the service: a
 * request is completed when the service ends, and its end date follows the service's due date.
 */
final class ServiceCancellationObserver
{
    public function __construct(private readonly ServiceCancellations $cancellations) {}

    public function updated(Service $service): void
    {
        if ($service->wasChanged('status') && in_array($service->status, ServiceCancellations::ENDED, true)) {
            $this->cancellations->complete($service);
        } elseif ($service->wasChanged('next_due_date') && $service->next_due_date !== null) {
            $this->cancellations->moveEnd($service);
        }
    }
}

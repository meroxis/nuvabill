<?php

namespace App\Http\Controllers\Admin;

use App\Billing\ServiceCancellations;
use App\Http\Controllers\Controller;
use App\Models\CancellationRequest;
use App\Provisioning\Provisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Admin → Services → Cancellation requests. The list links to each service, where staff confirm or
 * decline the request, or end the service.
 */
class CancellationController extends Controller
{
    public function index(Request $request): View
    {
        $show = in_array($request->query('show'), ['planned', 'all'], true) ? (string) $request->query('show') : 'waiting';

        return view('admin.services.cancellations', [
            'show' => $show,
            'waiting' => CancellationRequest::query()->needsStaff()->count(),
            'requests' => CancellationRequest::query()
                ->with('service.product', 'client', 'admin')
                ->when($show === 'waiting', fn ($query) => $query->needsStaff()->oldest('id'))
                ->when($show === 'planned', fn ($query) => $query->live()->whereNotNull('ends_on')->orderBy('ends_on')->orderBy('id'))
                ->when($show === 'all', fn ($query) => $query->latest('id'))
                ->paginate(25)
                ->withQueryString(),
        ]);
    }

    public function confirm(Request $request, CancellationRequest $cancellation, ServiceCancellations $cancellations): RedirectResponse
    {
        return $cancellations->confirm($cancellation, $request->user('admin'))
            ? back()->with('status', __('Confirmed. We remind you here on the day the service should end.'))
            : $this->alreadyHandled();
    }

    public function decline(Request $request, CancellationRequest $cancellation, ServiceCancellations $cancellations): RedirectResponse
    {
        $data = $request->validate(['staff_reply' => ['required', 'string', 'max:2000']]);

        return $cancellations->decline($cancellation, $request->user('admin'), $data['staff_reply'])
            ? back()->with('status', __('Declined, and the client was told. The service renews as before.'))
            : $this->alreadyHandled();
    }

    /**
     * End the service: its account is removed from the server, and the request is completed with it
     * (ServiceCancellationObserver). Its own unpaid invoices are cancelled only once that worked.
     */
    public function terminate(Request $request, CancellationRequest $cancellation, ServiceCancellations $cancellations, Provisioner $provisioner): RedirectResponse
    {
        $request->validate(['cancel_invoices' => ['boolean']]);

        if (! $cancellation->status->isLive()) {
            return $this->alreadyHandled();
        }

        $service = $cancellation->service;
        // Checked again inside the service's lock: the client may take the request back meanwhile.
        $result = $provisioner->terminate($service, fn (): bool => $cancellation->refresh()->status->isLive());

        if (! $result->success) {
            return $cancellation->refresh()->status->isLive() ? back()->with('error', $result->message) : $this->alreadyHandled();
        }

        if ($request->boolean('cancel_invoices')) {
            $cancellations->cancelOwnInvoices($service);
        }

        return back()->with('status', __('The service was ended, and the client was told.'));
    }

    private function alreadyHandled(): RedirectResponse
    {
        return back()->with('error', __('This request was already handled or taken back.'));
    }
}

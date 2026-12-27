<?php

namespace App\Http\Controllers\Client;

use App\Billing\ServiceCancellations;
use App\Enums\CancellationStatus;
use App\Http\Controllers\Controller;
use App\Models\CancellationRequest;
use App\Models\Service;
use App\Support\ContentLanguages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Client area → a service → Cancel this service: ask to end it now or at the end of the paid
 * period, and take that back. Staff end the service.
 */
class CancellationController extends Controller
{
    public function show(Request $request, Service $service, ServiceCancellations $cancellations): View
    {
        $this->authorizeOwner($request, $service);
        $live = $cancellations->liveFor($service);
        abort_unless($live !== null || $cancellations->enabled(), 404);

        $service->load('product');
        $last = CancellationRequest::query()->where('service_id', $service->id)->latest('id')->first();

        ContentLanguages::show([$service->product]);

        return view('theme::client.services.cancel', [
            'service' => $service,
            'live' => $live,
            'declined' => $last?->status === CancellationStatus::Declined ? $last : null,
            'canRequest' => $cancellations->canRequest($service),
            'hasPeriodEnd' => $cancellations->hasPeriodEnd($service),
        ]);
    }

    public function store(Request $request, Service $service, ServiceCancellations $cancellations): RedirectResponse
    {
        $this->authorizeOwner($request, $service);
        abort_unless($cancellations->enabled(), 404);

        $data = $request->validate([
            'timing' => ['required', Rule::in([CancellationRequest::WHEN_NOW, CancellationRequest::WHEN_PERIOD_END])],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $cancellations->request($service, $data['timing'], $data['reason'] ?? null);
        } catch (RuntimeException $exception) {
            return back()->withInput()->with('error', $this->refusalMessage($exception));
        }

        return redirect()->route('client.services.show', $service)->with('status', __('We got your request to cancel this service.'));
    }

    public function destroy(Request $request, Service $service, ServiceCancellations $cancellations): RedirectResponse
    {
        $this->authorizeOwner($request, $service);

        $live = $cancellations->liveFor($service);

        if ($live === null || ! $cancellations->withdraw($live)) {
            return redirect()->route('client.services.show', $service)->with('error', __('There is no open request to cancel this service.'));
        }

        return redirect()->route('client.services.show', $service)->with('status', __('Your service stays, and renews as before.'));
    }

    private function authorizeOwner(Request $request, Service $service): void
    {
        abort_unless($service->client_id === $request->user('web')->id, 404);
    }
}

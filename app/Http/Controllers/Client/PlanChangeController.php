<?php

namespace App\Http\Controllers\Client;

use App\Billing\PlanChanges;
use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Models\PlanChange;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceResourceOption;
use App\Support\ContentLanguages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * Client area → a service → Change plan: pick a bigger or smaller plan and see what it costs.
 */
class PlanChangeController extends Controller
{
    public function show(Request $request, Service $service, PlanChanges $changes): View
    {
        $this->authorizeOwner($request, $service);
        abort_unless($changes->enabled(), 404);

        $service->load('product', 'client', 'resources.option');
        $blocked = $changes->blockedReason($service);
        $options = $blocked === null ? $changes->targets($service)->map(fn (Product $product): array => [
            'product' => $product,
            'quote' => $changes->quote($service, $product),
        ]) : collect();

        $pending = $changes->pendingFor($service);
        ContentLanguages::show([$service->product, $pending?->toProduct, ...$options->pluck('product')]);

        return view('theme::client.services.change-plan', [
            'service' => $service,
            'blocked' => $blocked,
            'pending' => $pending,
            'options' => $options,
            'modeFor' => fn (int $difference): string => $changes->modeFor($difference, $service),
            // The extras move with the service; the page says so.
            'extras' => $service->resources->filter(fn (ServiceResourceOption $row): bool => $row->isActive())->values(),
        ]);
    }

    public function store(Request $request, Service $service, PlanChanges $changes): RedirectResponse
    {
        $this->authorizeOwner($request, $service);
        abort_unless($changes->enabled(), 404);

        $data = $request->validate(['product_id' => ['required', 'integer']]);
        $product = Product::query()->findOrFail($data['product_id']);

        try {
            $change = $changes->start($service->load('product', 'client'), $product);
        } catch (RuntimeException $exception) {
            return back()->with('error', $this->refusalMessage($exception));
        }

        return match (true) {
            $change->status === PlanChange::STATUS_APPLIED => redirect()->route('client.services.show', $service)
                ->with('status', __('Your plan is now :plan.', ['plan' => $product->localized('title')])),
            $change->mode === PlanChange::MODE_RENEWAL => redirect()->route('client.services.show', $service)
                ->with('status', __('Your plan changes to :plan on :date.', ['plan' => $product->localized('title'), 'date' => $change->apply_on->translatedFormat('d M Y')])),
            $change->invoice !== null => redirect()->route('client.invoices.show', $change->invoice)
                ->with('status', __('Pay this invoice and your plan changes to :plan straight away.', ['plan' => $product->localized('title')])),
            default => redirect()->route('client.services.show', $service),
        };
    }

    public function destroy(Request $request, Service $service, PlanChanges $changes): RedirectResponse
    {
        $this->authorizeOwner($request, $service);

        $pending = $changes->pendingFor($service);

        if ($pending !== null) {
            try {
                $changes->cancel($pending);
            } catch (RuntimeException $exception) {
                $message = $this->refusalMessage($exception);
                // Money on the invoice that cannot go back to the wallet by itself needs staff.
                $stuck = $pending->invoice?->refresh()->status === InvoiceStatus::Unpaid && $pending->invoice->amount_paid > 0;

                return back()->with('error', $stuck ? __('Part of the invoice for this change is already paid. Contact us to stop the change.') : $message);
            }
        }

        return redirect()->route('client.services.show', $service)->with('status', __('The plan change was stopped.'));
    }

    private function authorizeOwner(Request $request, Service $service): void
    {
        abort_unless($service->client_id === $request->user('web')->id, 404);
    }
}

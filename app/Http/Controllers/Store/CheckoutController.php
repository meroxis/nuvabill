<?php

namespace App\Http\Controllers\Store;

use App\Billing\Cart;
use App\Billing\CartRenewals;
use App\Billing\CouponUnavailable;
use App\Billing\OrderPlacer;
use App\Billing\ResourceSoldOut;
use App\Billing\SoldOut;
use App\Billing\Taxes;
use App\Billing\Wallet;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CheckoutController extends Controller
{
    public function show(Request $request, Cart $cart): View|RedirectResponse
    {
        if ($cart->isEmpty()) {
            return redirect()->route('cart.show');
        }

        $client = $request->user('web');

        if ($client === null) {
            $request->session()->put('url.intended', route('checkout.show'));
        }

        $currency = $client?->currency ?? (string) setting('billing.currency');

        $lines = $cart->lines($currency, $client);
        $tax = app(Taxes::class)->forCart($lines, $client);

        return view('theme::checkout', [
            'client' => $client,
            'lines' => $lines,
            'total' => $tax['total'],
            'tax' => $tax,
            'walletPays' => app(Wallet::class)->paysOnOrder($client, $tax['total'], $currency),
            'renewals' => app(CartRenewals::class)->texts($lines, $currency, $client),
            'discount' => $lines->sum(fn ($line): int => $line->discount),
            'coupon' => $cart->coupon($currency, $client),
            'couponProblem' => $cart->couponProblem($currency, $client),
            'currency' => $currency,
            'termsUrl' => setting('orders.accept_terms_url'),
        ]);
    }

    public function store(Request $request, Cart $cart, OrderPlacer $placer): RedirectResponse
    {
        if (filled(setting('orders.accept_terms_url'))) {
            $request->validate(['accept_terms' => ['accepted']], ['accept_terms.accepted' => __('Please accept the terms of service.')]);
        }

        $client = $request->user('web');
        $coupon = $cart->coupon($client->currency, $client);
        $lines = $cart->lines($client->currency, $client);

        if ($lines->isEmpty()) {
            return redirect()->route('cart.show')->with('error', __('Your cart is empty.'));
        }

        // Only trust the visitor's country when a trusted proxy such as Cloudflare added it.
        $ipCountry = $request->isFromTrustedProxy() ? $request->header('CF-IPCountry') : null;

        try {
            $order = $placer->place($client, $lines, $request->ip(), $ipCountry, $coupon);
        } catch (SoldOut|ResourceSoldOut $exception) {
            return redirect()->route('cart.show')->with('error', $exception->getMessage());
        } catch (CouponUnavailable $exception) {
            // Another order used the coupon up a moment ago: the cart shows the full prices again.
            $cart->setCoupon(null);

            return redirect()->route('cart.show')->with('error', $exception->reason());
        }

        $cart->clear();

        $invoice = $order->invoice;
        $wallet = app(Wallet::class);

        if ($invoice->isPayable()) {
            return redirect()->route('client.invoices.show', $invoice)->with('status', $wallet->orderMessage(__('Thank you! Order #:number is placed. Pay the invoice below to start your service.', ['number' => $order->number]), $invoice));
        }

        return redirect()->route('client.dashboard')->with('status', $wallet->orderMessage(__('Thank you! Order #:number is placed.', ['number' => $order->number]), $invoice));
    }
}

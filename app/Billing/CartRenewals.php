<?php

namespace App\Billing;

use App\Models\Client;
use App\Support\Locales;
use Illuminate\Support\Collection;

/**
 * What the things in a cart cost again later, as clients will be billed: with the tax of their
 * country, without coupons and setup fees. A domain often renews at another price than its first
 * year, so the store says both before the client orders.
 */
class CartRenewals
{
    public function __construct(private Taxes $taxes) {}

    /**
     * One text for each line that renews, for example "Starter renews at $9.44 monthly, with tax".
     *
     * @param  Collection<int, CartLine>  $lines
     * @return list<string>
     */
    public function texts(Collection $lines, string $currency, ?Client $client, ?string $country = null, ?string $state = null): array
    {
        $texts = [];

        foreach ($lines as $line) {
            $net = $this->net($line);

            if ($net <= 0) {
                continue;
            }

            $amount = $this->withTax($line, $client, $country, $state);
            $values = ['item' => $line->isDomain() ? $line->domain : $line->title(), 'amount' => $this->price($line, $amount, $currency)];
            $texts[] = $amount > $net ? __(':item renews at :amount, with tax', $values) : __(':item renews at :amount', $values);
        }

        return $texts;
    }

    /**
     * What one line costs each renewal, tax included, in minor units.
     */
    public function withTax(CartLine $line, ?Client $client, ?string $country = null, ?string $state = null): int
    {
        $net = $this->net($line);
        $rule = $this->taxes->ruleFor($client, $client === null ? $country : null, $client === null ? $state : null);

        if ($rule === null || $this->taxes->inclusive() || ! $this->taxes->productIsTaxable($line->product)) {
            return $net;
        }

        return $net + Taxes::amount($net, $rule->rate, false);
    }

    /**
     * An amount with how often it is paid: "$9.44 monthly", "$15.74 / year".
     */
    public function price(CartLine $line, int $amount, string $currency): string
    {
        $money = money($amount, $currency);

        return match (true) {
            ! $line->isDomain() => __(':amount :cycle', ['amount' => $money, 'cycle' => Locales::inSentence((string) $line->cycle?->label())]),
            $line->years === 1 => __(':price / year', ['price' => $money]),
            default => $money.' / '.trans_choice(':count year|:count years', $line->years, ['count' => $line->years]),
        };
    }

    private function net(CartLine $line): int
    {
        return $line->isDomain() ? (int) $line->tldPrice?->priceFor('renew', $line->years) : $line->renewalAmount();
    }
}

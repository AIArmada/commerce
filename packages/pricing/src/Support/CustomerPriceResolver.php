<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Support;

use AIArmada\Pricing\Contracts\CustomerPriceResolverInterface;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Queries\EligiblePriceLists;
use Illuminate\Support\Arr;

final class CustomerPriceResolver implements CustomerPriceResolverInterface
{
    use ResolvesCurrency;
    use ResolvesEffectiveAt;

    /**
     * @param  array<string, mixed>  $context
     */
    public function resolve(string $priceableType, string $priceableId, int $quantity, array $context): ?int
    {
        $customerId = Arr::get($context, 'customer_id');

        if (! is_string($customerId) || $customerId === '') {
            return null;
        }

        $effectiveAt = $this->resolveEffectiveAt($context);
        $currency = $this->resolveCurrency($context);
        $priceTable = (new Price)->getTable();

        $eligibleLists = EligiblePriceLists::query($context, $effectiveAt, $currency)
            ->where('customer_id', $customerId)
            ->select(['id', 'priority']);

        $price = Price::query()
            ->select($priceTable . '.*')
            ->joinSub($eligibleLists, 'customer_price_lists', $priceTable . '.price_list_id', '=', 'customer_price_lists.id')
            ->where($priceTable . '.priceable_type', $priceableType)
            ->where($priceTable . '.priceable_id', $priceableId)
            ->where($priceTable . '.currency', $currency)
            ->active($effectiveAt)
            ->forQuantity($quantity)
            ->orderByDesc('customer_price_lists.priority')
            ->orderByDesc($priceTable . '.min_quantity')
            ->orderBy($priceTable . '.amount')
            ->orderBy($priceTable . '.id')
            ->value($priceTable . '.amount');

        return $price === null ? null : (int) $price;
    }
}

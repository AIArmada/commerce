<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class EnsureListPrice
{
    public function __construct(private SavePrice $savePrice) {}

    public function execute(
        PriceList $priceList,
        string $priceableType,
        string $priceableId,
        int $amount,
        ?int $compareAmount,
        string $currency,
    ): Price {
        return DB::transaction(function () use ($priceList, $priceableType, $priceableId, $amount, $compareAmount, $currency): Price {
            $priceList = PriceList::query()->forOwner()->whereKey($priceList->getKey())->lockForUpdate()->firstOrFail();
            $identity = [
                'price_list_id' => $priceList->getKey(),
                'priceable_type' => $priceableType,
                'priceable_id' => $priceableId,
                'min_quantity' => 1,
            ];
            $values = [
                'amount' => $amount,
                'compare_amount' => $compareAmount,
                'currency' => $currency,
                'deactivated_at' => null,
            ];

            $query = Price::query()->forOwner()->where($identity);
            $price = (clone $query)->lockForUpdate()->first();

            if ($price === null) {
                try {
                    return $this->savePrice->create([...$identity, ...$values]);
                } catch (UniqueConstraintViolationException $exception) {
                    $price = (clone $query)->lockForUpdate()->first();

                    if ($price === null) {
                        throw $exception;
                    }
                }
            }

            $price->fill($values);

            if ($price->isDirty() && ! $price->save()) {
                throw new RuntimeException('Pricing record write was cancelled.');
            }

            return $price;
        }, 3);
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Cart\Testing;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Contracts\RulesFactoryInterface;
use AIArmada\Cart\Models\CartItem;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Example implementation of RulesFactoryInterface for testing purposes.
 *
 * This factory provides common rule patterns that can be used in tests
 * and as a reference for building custom rule factories.
 *
 * @implements RulesFactoryInterface<Cart, CartItem>
 */
final class ExampleRulesFactory implements RulesFactoryInterface
{
    private const array SUPPORTED_KEYS = [
        'min_order_discount',
        'bulk_quantity_discount',
        'user_role_discount',
        'time_based_discount',
        'category_discount',
        'first_time_customer',
        'day_of_week_discount',
        'seasonal_discount',
        'voucher_min_order',
        'free_shipping_threshold',
    ];

    public function createRules(string $key, array $metadata = []): array
    {
        return match ($key) {
            'min_order_discount' => [
                fn (Cart $cart): bool => $cart->subtotalWithoutConditions()->getAmount() >=
                           ($metadata['min_amount'] ?? 100),
            ],

            'bulk_quantity_discount' => [
                fn (Cart $cart): bool => $cart->getTotalQuantity() >=
                           ($metadata['min_quantity'] ?? 10),
            ],

            'user_role_discount' => [
                function (Cart $cart) use ($metadata): bool {
                    $requiredRole = $metadata['required_role'] ?? 'premium';

                    return $requiredRole === 'premium';
                },
            ],

            'time_based_discount' => [
                function (Cart $cart) use ($metadata): bool {
                    $startTime = $metadata['start_time'] ?? '09:00';
                    $endTime = $metadata['end_time'] ?? '17:00';

                    return CarbonImmutable::now()->format('H:i') >= $startTime &&
                           CarbonImmutable::now()->format('H:i') <= $endTime;
                },
            ],

            'category_discount' => [
                function (Cart $cart) use ($metadata): bool {
                    $targetCategory = $metadata['category'] ?? 'electronics';

                    return $cart->getItems()->some(
                        fn ($item) => $item->getAttribute('category') === $targetCategory
                    );
                },
            ],

            'first_time_customer' => [
                fn (Cart $cart): bool => true,
            ],

            'day_of_week_discount' => [
                function (Cart $cart) use ($metadata): bool {
                    $targetDay = $metadata['day_of_week'] ?? 'Monday';

                    return CarbonImmutable::now()->format('l') === $targetDay;
                },
            ],

            'seasonal_discount' => [
                function (Cart $cart) use ($metadata): bool {
                    $season = $metadata['season'] ?? 'winter';
                    $currentMonth = (int) CarbonImmutable::now()->format('n');

                    return match ($season) {
                        'spring' => in_array($currentMonth, [3, 4, 5]),
                        'summer' => in_array($currentMonth, [6, 7, 8]),
                        'autumn' => in_array($currentMonth, [9, 10, 11]),
                        'winter' => in_array($currentMonth, [12, 1, 2]),
                        default => false,
                    };
                },
            ],

            'voucher_min_order' => [
                fn (Cart $cart): bool => $cart->subtotalWithoutConditions()->getAmount() >=
                           ($metadata['min_amount'] ?? 50),
            ],

            'free_shipping_threshold' => [
                fn (Cart $cart): bool => $cart->subtotalWithoutConditions()->getAmount() >=
                           ($metadata['free_shipping_threshold'] ?? 75),
            ],

            default => throw new InvalidArgumentException("Unknown rule factory key: {$key}")
        };
    }

    public function canCreateRules(string $key): bool
    {
        return in_array($key, self::SUPPORTED_KEYS, true);
    }

    /**
     * @return list<string>
     */
    public function getAvailableKeys(): array
    {
        return self::SUPPORTED_KEYS;
    }
}

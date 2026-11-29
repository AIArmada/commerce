<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Models\CheckoutSession;
use InvalidArgumentException;

final class CheckoutTaxSnapshot
{
    /**
     * @return list<array{
     *     line_id: string,
     *     index: int,
     *     cart: array<string, mixed>,
     *     pricing: array<string, mixed>,
     *     base: int,
     *     discount: int
     * }>
     */
    public static function lines(CheckoutSession $session, bool $requireStableIds = false): array
    {
        $cartItems = self::items($session->cart_snapshot);
        $pricingItems = self::items($session->pricing_data);

        $pricingById = [];
        $pricingByIndex = [];

        foreach ($pricingItems as $index => $pricingItem) {
            $pricingByIndex[$index] = $pricingItem;
            $itemId = $pricingItem['item_id'] ?? null;

            if ((! is_string($itemId) && ! is_int($itemId)) || (string) $itemId === '') {
                if ($requireStableIds) {
                    throw new InvalidArgumentException('Checkout tax calculation requires a stable pricing line identity.');
                }

                continue;
            }

            $id = (string) $itemId;

            if (isset($pricingById[$id])) {
                throw new InvalidArgumentException('Duplicate checkout pricing line identity.');
            }

            $pricingById[$id] = $pricingItem;
        }

        $lines = [];
        $seenCartIds = [];
        $matchedPricing = [];

        foreach ($cartItems as $index => $cartItem) {
            $itemId = $cartItem['id'] ?? null;
            $hasStableId = (is_string($itemId) || is_int($itemId)) && (string) $itemId !== '';

            if ($requireStableIds && ! $hasStableId) {
                throw new InvalidArgumentException('Checkout tax calculation requires a stable cart line identity.');
            }

            $lineId = $hasStableId ? (string) $itemId : '__line_' . $index;

            if (isset($seenCartIds[$lineId])) {
                throw new InvalidArgumentException('Duplicate checkout cart line identity.');
            }

            $seenCartIds[$lineId] = true;

            $pricingItem = [];

            if ($pricingById !== []) {
                if (! $hasStableId || ! isset($pricingById[$lineId]) || isset($matchedPricing[$lineId])) {
                    throw new InvalidArgumentException('Checkout pricing does not match the cart snapshot.');
                }

                $pricingItem = $pricingById[$lineId];
                $matchedPricing[$lineId] = true;
            } elseif ($pricingByIndex !== [] && isset($pricingByIndex[$index])) {
                $pricingItem = $pricingByIndex[$index];
            }

            $quantity = max(1, (int) ($pricingItem['quantity'] ?? $cartItem['quantity'] ?? 1));
            $lineTotal = $pricingItem['line_total']
                ?? ((int) ($pricingItem['unit_price'] ?? $cartItem['price'] ?? 0) * $quantity);

            $lines[] = [
                'line_id' => $lineId,
                'index' => $index,
                'cart' => $cartItem,
                'pricing' => $pricingItem,
                'base' => max(0, (int) $lineTotal),
                'discount' => 0,
            ];
        }

        if ($pricingById !== [] && count($matchedPricing) !== count($pricingById)) {
            throw new InvalidArgumentException('Checkout pricing contains an unknown cart line.');
        }

        if ($lines === []) {
            return [];
        }

        $bases = array_column($lines, 'base');
        $discounts = self::allocateDiscount((int) $session->discount_total, $bases);

        foreach ($lines as $index => &$line) {
            $line['discount'] = $discounts[$index] ?? 0;
        }
        unset($line);

        return $lines;
    }

    /**
     * @param  list<array{
     *     line_id: string,
     *     index: int,
     *     cart: array<string, mixed>,
     *     pricing: array<string, mixed>,
     *     base: int,
     *     discount: int
     * }>|null  $lines
     * @return array{
     *     lines: array<string, array{discount: int, additional_tax: int, included_tax: int}>,
     *     discounts: array<string, int>,
     *     shipping_additional_tax: int
     * }
     */
    public static function reconcile(CheckoutSession $session, ?array $lines = null): array
    {
        self::assertNonNegativeInteger($session->discount_total, 'Checkout discount total');
        self::assertNonNegativeInteger($session->tax_total, 'Checkout tax total');
        self::assertNonNegativeInteger($session->shipping_total, 'Checkout shipping total');

        $taxData = $session->tax_data ?? [];
        $rawLines = $taxData['lines'] ?? [];

        if (! is_array($rawLines)) {
            throw new InvalidArgumentException('Checkout tax data lines must be an array.');
        }

        $lines ??= self::lines($session, $rawLines !== []);
        $discounts = [];

        foreach ($lines as $line) {
            $discounts[$line['line_id']] = $line['discount'];
        }

        $effectiveDiscount = array_sum($discounts);

        if ($effectiveDiscount !== self::effectiveDiscount($session, $lines)) {
            throw new InvalidArgumentException('Checkout discount allocation does not reconcile with the checkout discount total.');
        }

        $shippingTax = $taxData['shipping_additional_tax'] ?? 0;

        if (! is_int($shippingTax) || $shippingTax < 0) {
            throw new InvalidArgumentException('Checkout shipping tax must be a non-negative integer.');
        }

        if ($rawLines === []) {
            if ($shippingTax !== (int) $session->tax_total || ($shippingTax > 0 && $discounts !== [])) {
                throw new InvalidArgumentException('Order tax snapshot is missing canonical line data.');
            }

            return [
                'lines' => [],
                'discounts' => $discounts,
                'shipping_additional_tax' => $shippingTax,
            ];
        }

        $taxLines = [];

        foreach ($rawLines as $lineId => $taxLine) {
            $key = (string) $lineId;

            if (! isset($discounts[$key]) || isset($taxLines[$key])) {
                throw new InvalidArgumentException('Order tax snapshot does not match the checkout lines.');
            }

            if (! is_array($taxLine)) {
                throw new InvalidArgumentException('Order tax snapshot lines must be arrays.');
            }

            foreach (['discount', 'additional_tax', 'included_tax'] as $field) {
                if (! isset($taxLine[$field]) || ! is_int($taxLine[$field]) || $taxLine[$field] < 0) {
                    throw new InvalidArgumentException(sprintf('Order tax snapshot line "%s" has an invalid %s.', $key, $field));
                }
            }

            if ($taxLine['discount'] !== $discounts[$key]) {
                throw new InvalidArgumentException('Order tax snapshot does not reconcile with checkout discounts.');
            }

            $taxLines[$key] = [
                'discount' => $taxLine['discount'],
                'additional_tax' => $taxLine['additional_tax'],
                'included_tax' => $taxLine['included_tax'],
            ];
        }

        if (count($taxLines) !== count($discounts)) {
            throw new InvalidArgumentException('Order tax snapshot does not cover every checkout line.');
        }

        if (array_sum(array_column($taxLines, 'additional_tax')) + $shippingTax !== (int) $session->tax_total) {
            throw new InvalidArgumentException('Order tax snapshot does not reconcile with checkout tax.');
        }

        if (isset($taxData['additional_total']) && (! is_int($taxData['additional_total']) || $taxData['additional_total'] !== (int) $session->tax_total)) {
            throw new InvalidArgumentException('Order tax snapshot additional total does not reconcile with checkout tax.');
        }

        return [
            'lines' => $taxLines,
            'discounts' => $discounts,
            'shipping_additional_tax' => $shippingTax,
        ];
    }

    /**
     * @param  list<array{
     *     line_id: string,
     *     index: int,
     *     cart: array<string, mixed>,
     *     pricing: array<string, mixed>,
     *     base: int,
     *     discount: int
     * }>  $lines
     */
    public static function effectiveDiscount(CheckoutSession $session, array $lines): int
    {
        return min(max(0, (int) $session->discount_total), array_sum(array_column($lines, 'base')));
    }

    /**
     * @param  array<int, int>  $bases
     * @return array<int, int>
     */
    public static function allocateDiscount(int $amount, array $bases): array
    {
        $allocations = array_fill(0, count($bases), 0);
        $remainingAmount = min(max(0, $amount), array_sum($bases));
        $positiveIndexes = array_values(array_filter(
            array_keys($bases),
            static fn (int $index): bool => ($bases[$index] ?? 0) > 0,
        ));

        if ($positiveIndexes === [] || $remainingAmount === 0) {
            return $allocations;
        }

        $remainingBase = array_sum(array_intersect_key($bases, array_flip($positiveIndexes)));

        foreach ($positiveIndexes as $position => $index) {
            if ($position === array_key_last($positiveIndexes)) {
                $allocations[$index] = $remainingAmount;

                break;
            }

            $base = $bases[$index];
            $allocated = (int) floor(($base / $remainingBase) * $remainingAmount);

            $allocations[$index] = $allocated;
            $remainingAmount -= $allocated;
            $remainingBase -= $base;
        }

        return $allocations;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function items(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        $items = $data['items'] ?? [];

        if (! is_array($items)) {
            return [];
        }

        $normalized = [];

        foreach (array_values($items) as $item) {
            if (! is_array($item)) {
                throw new InvalidArgumentException('Checkout line snapshots must contain arrays.');
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    private static function assertNonNegativeInteger(mixed $value, string $label): void
    {
        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException(sprintf('%s must be a non-negative integer.', $label));
        }
    }
}

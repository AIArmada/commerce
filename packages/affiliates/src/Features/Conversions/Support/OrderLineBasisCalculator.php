<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Support;

use InvalidArgumentException;

final class OrderLineBasisCalculator
{
    /**
     * Compute per-line commission bases for an order.
     *
     * Each input line is an array with keys: key, sku, purchasable_type,
     * purchasable_id, category, quantity, unit_price_minor, discount_minor,
     * tax_minor, net_revenue_minor (optional), margin_minor (optional).
     * Order-level discount and shipping totals are apportioned across all
     * lines by gross weight (unit_price * quantity) with deterministic
     * integer remainders before basis components are applied.
     *
     * Options: include_discount (default true), include_tax (default false),
     * include_shipping (default false), basis_source ('components'|'net_revenue',
     * default 'components'), eligible/excluded rule sets with skus,
     * purchasables and categories lists.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $options
     * @return array{lines: list<array<string, mixed>>, total_basis_minor: int, eligible_basis_minor: int}
     */
    public function calculate(array $lines, int $orderDiscountMinor, int $orderShippingMinor, array $options = []): array
    {
        if ($lines === [] || ! array_is_list($lines)) {
            throw new InvalidArgumentException('Order-line basis requires at least one line.');
        }

        if ($orderDiscountMinor < 0 || $orderShippingMinor < 0) {
            throw new InvalidArgumentException('Order discount and shipping totals must not be negative.');
        }

        $includeDiscount = (bool) ($options['include_discount'] ?? true);
        $includeTax = (bool) ($options['include_tax'] ?? false);
        $includeShipping = (bool) ($options['include_shipping'] ?? false);
        $basisSource = (string) ($options['basis_source'] ?? 'components');

        if (! in_array($basisSource, ['components', 'net_revenue'], true)) {
            throw new InvalidArgumentException('Unsupported order-line basis source.');
        }

        $weights = [];
        $seenKeys = [];

        foreach ($lines as $index => $line) {
            $key = $line['key'] ?? null;

            if (! is_string($key) || $key === '' || isset($seenKeys[$key])) {
                throw new InvalidArgumentException("Order line [{$index}] requires a unique non-empty key.");
            }

            $seenKeys[$key] = true;

            $quantity = (int) ($line['quantity'] ?? 0);
            $unitPrice = (int) ($line['unit_price_minor'] ?? 0);

            if ($quantity < 0 || $unitPrice < 0) {
                throw new InvalidArgumentException("Order line [{$key}] quantity and unit price must not be negative.");
            }

            $weights[] = $quantity * $unitPrice;
        }

        $discountShares = MinorApportioner::apportion($orderDiscountMinor, $weights);
        $shippingShares = MinorApportioner::apportion($orderShippingMinor, $weights);

        $results = [];
        $totalBasis = 0;
        $eligibleBasis = 0;

        foreach ($lines as $index => $line) {
            $exclusion = $this->exclusionReason($line, $options);
            $eligible = $exclusion === null;

            $lineDiscount = (int) ($line['discount_minor'] ?? 0) + $discountShares[$index];
            $lineTax = (int) ($line['tax_minor'] ?? 0);
            $lineShipping = $shippingShares[$index];

            if ($basisSource === 'net_revenue' && isset($line['net_revenue_minor']) && is_numeric($line['net_revenue_minor'])) {
                $basis = (int) $line['net_revenue_minor'];
            } else {
                $basis = (int) ($line['unit_price_minor'] ?? 0) * (int) ($line['quantity'] ?? 0);

                if ($includeDiscount) {
                    $basis -= $lineDiscount;
                }

                if ($includeTax) {
                    $basis += $lineTax;
                }

                if ($includeShipping) {
                    $basis += $lineShipping;
                }
            }

            $basis = max(0, $basis);
            $totalBasis += $basis;

            if ($eligible) {
                $eligibleBasis += $basis;
            }

            $results[] = [
                'key' => (string) $line['key'],
                'sku' => isset($line['sku']) && is_string($line['sku']) ? $line['sku'] : null,
                'purchasable_type' => isset($line['purchasable_type']) && is_string($line['purchasable_type']) ? $line['purchasable_type'] : null,
                'purchasable_id' => isset($line['purchasable_id']) && is_string($line['purchasable_id']) ? $line['purchasable_id'] : null,
                'category' => isset($line['category']) && is_string($line['category']) ? $line['category'] : null,
                'quantity' => (int) ($line['quantity'] ?? 0),
                'unit_price_minor' => (int) ($line['unit_price_minor'] ?? 0),
                'discount_minor' => $lineDiscount,
                'tax_minor' => $lineTax,
                'shipping_minor' => $lineShipping,
                'basis_minor' => $basis,
                'is_eligible' => $eligible,
                'exclusion_reason' => $exclusion,
                'net_revenue_minor' => isset($line['net_revenue_minor']) && is_numeric($line['net_revenue_minor']) ? (int) $line['net_revenue_minor'] : null,
                'margin_minor' => isset($line['margin_minor']) && is_numeric($line['margin_minor']) ? (int) $line['margin_minor'] : null,
            ];
        }

        return [
            'lines' => $results,
            'total_basis_minor' => $totalBasis,
            'eligible_basis_minor' => $eligibleBasis,
        ];
    }

    /**
     * Distribute a conversion commission across eligible lines by basis.
     *
     * @param  list<array<string, mixed>>  $calculatedLines
     * @return list<int> commission per line, aligned with input order
     */
    public function distributeCommission(int $commissionMinor, array $calculatedLines): array
    {
        $weights = array_map(
            static fn (array $line): int => (bool) ($line['is_eligible'] ?? false) ? max(0, (int) ($line['basis_minor'] ?? 0)) : 0,
            $calculatedLines,
        );

        if ($weights === [] || array_sum($weights) === 0) {
            return array_fill(0, count($calculatedLines), 0);
        }

        return MinorApportioner::apportion($commissionMinor, $weights);
    }

    /** @param array<string, mixed> $line */
    /** @param array<string, mixed> $options */
    private function exclusionReason(array $line, array $options): ?string
    {
        $sku = isset($line['sku']) && is_string($line['sku']) ? $line['sku'] : null;
        $purchasable = $this->purchasableToken($line);
        $category = isset($line['category']) && is_string($line['category']) ? $line['category'] : null;

        $excluded = is_array($options['excluded'] ?? null) ? $options['excluded'] : [];

        if ($sku !== null && in_array($sku, $this->stringList($excluded['skus'] ?? []), true)) {
            return 'excluded_sku';
        }

        if ($purchasable !== null && in_array($purchasable, $this->stringList($excluded['purchasables'] ?? []), true)) {
            return 'excluded_purchasable';
        }

        if ($category !== null && in_array($category, $this->stringList($excluded['categories'] ?? []), true)) {
            return 'excluded_category';
        }

        $eligible = is_array($options['eligible'] ?? null) ? $options['eligible'] : [];
        $eligibleSkus = $this->stringList($eligible['skus'] ?? []);
        $eligiblePurchasables = $this->stringList($eligible['purchasables'] ?? []);
        $eligibleCategories = $this->stringList($eligible['categories'] ?? []);

        if ($eligibleSkus === [] && $eligiblePurchasables === [] && $eligibleCategories === []) {
            return null;
        }

        if ($sku !== null && in_array($sku, $eligibleSkus, true)) {
            return null;
        }

        if ($purchasable !== null && in_array($purchasable, $eligiblePurchasables, true)) {
            return null;
        }

        if ($category !== null && in_array($category, $eligibleCategories, true)) {
            return null;
        }

        return 'not_eligible';
    }

    /** @param array<string, mixed> $line */
    private function purchasableToken(array $line): ?string
    {
        $type = $line['purchasable_type'] ?? null;
        $id = $line['purchasable_id'] ?? null;

        if (is_string($type) && $type !== '' && is_string($id) && $id !== '') {
            return $type . ':' . $id;
        }

        return null;
    }

    /**
     * @param  mixed  $values
     * @return list<string>
     */
    private function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $value): string => is_string($value) ? $value : '',
            $values,
        ), static fn (string $value): bool => $value !== ''));
    }
}

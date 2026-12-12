<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers;

use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutTaxContextResolver;
use AIArmada\Checkout\Runtime\CheckoutTaxProvider;
use AIArmada\Checkout\Support\CheckoutTaxSnapshot;
use AIArmada\Tax\Contracts\TaxCalculatorInterface;
use AIArmada\Tax\Data\TaxResultData;
use AIArmada\Tax\Services\TaxCalculationMemo;
use InvalidArgumentException;

final class TaxAdapter implements CheckoutTaxProvider
{
    /**
     * Calculate tax for the checkout session.
     *
     * @return array{total: int, included_total: int, additional_total: int, lines: array<string, array{discount: int, additional_tax: int, included_tax: int}>, shipping_additional_tax: int, rate: float, breakdown: array<array<string, mixed>>, taxable_amount: int, exempt: bool}
     */
    public function calculateTax(CheckoutSession $session): array
    {
        if (! \interface_exists(TaxCalculatorInterface::class) || ! app()->bound(TaxCalculatorInterface::class)) {
            return $this->getDefaultTaxResult($session);
        }

        /** @var TaxCalculatorInterface $taxCalculator */
        $taxCalculator = app(TaxCalculatorInterface::class);

        $context = $this->buildTaxContext($session);
        $context['_tax_memo'] = new TaxCalculationMemo;
        $contextResolver = app(CheckoutTaxContextResolver::class);
        $taxableItems = $this->buildTaxableItems($session);

        $totalTax = 0;
        $includedTax = 0;
        $weightedRateAmount = 0;
        $weightedRateBase = 0;
        $taxableAmount = 0;
        $breakdown = [];
        $lines = [];
        $shippingAdditionalTax = 0;
        $isExempt = true;
        $evaluatedAny = false;

        foreach ($taxableItems as $taxableItem) {
            $lineId = $taxableItem['line_id'];
            $lines[$lineId] = [
                'discount' => $taxableItem['discount'],
                'additional_tax' => 0,
                'included_tax' => 0,
            ];
            $lineTaxableAmount = $taxableItem['taxable_amount'];

            if ($lineTaxableAmount <= 0) {
                continue;
            }

            $evaluatedAny = true;
            $resolved = $contextResolver->resolve($session, (string) $lineId);
            $taxClass = array_key_exists('tax_class', $resolved) ? $resolved['tax_class'] : ($taxableItem['tax_class'] ?? 'standard');

            if (! is_string($taxClass) || mb_trim($taxClass) === '') {
                throw new InvalidArgumentException('Checkout tax class must be a non-empty string.');
            }

            $result = $taxCalculator->calculateTax(
                amountInCents: $lineTaxableAmount,
                taxClass: $taxClass,
                context: $this->supplyContext($context, $resolved),
            );

            $taxableAmount += $lineTaxableAmount;
            $lines[$lineId][$result->includedInPrice ? 'included_tax' : 'additional_tax'] = $result->taxAmount;
            $totalTax += $result->taxAmount;
            $includedTax += $result->includedInPrice ? $result->taxAmount : 0;
            $weightedRateAmount += $result->ratePercentage * $lineTaxableAmount;
            $weightedRateBase += $lineTaxableAmount;
            $isExempt = $isExempt && $result->isExempt();
            array_push($breakdown, ...$this->normalizeBreakdown($result, 'items', (string) $lineId));
        }

        if ($session->shipping_total > 0) {
            $evaluatedAny = true;
            $shippingResult = $taxCalculator->calculateShippingTax(
                shippingAmountInCents: $session->shipping_total,
                context: $this->supplyContext($context, $contextResolver->resolve($session, null)),
            );

            $shippingAdditionalTax = $shippingResult->includedInPrice ? 0 : $shippingResult->taxAmount;
            $totalTax += $shippingResult->taxAmount;
            $includedTax += $shippingResult->includedInPrice ? $shippingResult->taxAmount : 0;
            $weightedRateAmount += $shippingResult->ratePercentage * $session->shipping_total;
            $weightedRateBase += $session->shipping_total;
            $isExempt = $isExempt && $shippingResult->isExempt();

            if ($shippingResult->taxAmount > 0 || ! $shippingResult->isExempt()) {
                $taxableAmount += $session->shipping_total;
            }

            array_push($breakdown, ...$this->normalizeBreakdown($shippingResult, 'shipping'));
        }

        $rate = $weightedRateBase > 0
            ? round(($weightedRateAmount / $weightedRateBase) / 100, 2)
            : 0.0;

        return [
            'total' => $totalTax,
            'included_total' => $includedTax,
            'additional_total' => $totalTax - $includedTax,
            'lines' => $lines,
            'shipping_additional_tax' => $shippingAdditionalTax,
            'rate' => $rate,
            'breakdown' => $breakdown,
            'taxable_amount' => $taxableAmount,
            'exempt' => $evaluatedAny && $isExempt,
        ];
    }

    /**
     * @return array{total: int, included_total: int, additional_total: int, lines: array<string, array{discount: int, additional_tax: int, included_tax: int}>, shipping_additional_tax: int, rate: float, breakdown: array<mixed>, taxable_amount: int, exempt: bool}
     */
    private function getDefaultTaxResult(CheckoutSession $session): array
    {
        return [
            'total' => 0,
            'included_total' => 0,
            'additional_total' => 0,
            'lines' => [],
            'shipping_additional_tax' => 0,
            'rate' => 0.0,
            'breakdown' => [],
            'taxable_amount' => max(0, $session->subtotal - $session->discount_total),
            'exempt' => false,
        ];
    }

    /**
     * Preserve the checkout-owned identity, currency and calculation instant.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $resolved
     * @return array<string, mixed>
     */
    private function supplyContext(array $base, array $resolved): array
    {
        $protected = array_fill_keys(['_tax_memo', 'currency', 'calculated_at', 'customer_id', 'customer_type', 'exemptable', 'exemptable_id', 'exemptable_type', 'customer', 'owner', 'zone_id', 'is_shipping', 'tax_class'], true);

        return array_replace($base, array_diff_key($resolved, $protected));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTaxContext(CheckoutSession $session): array
    {
        $shippingAddress = $session->shipping_data ?? [];
        $billingAddress = $session->billing_data ?? [];
        $preferredAddress = $shippingAddress !== [] ? $shippingAddress : $billingAddress;

        return [
            'currency' => $session->currency,
            'calculated_at' => now()->toImmutable(),
            'address' => $preferredAddress,
            'shipping_address' => $shippingAddress,
            'billing_address' => $billingAddress,
            'customer_id' => $session->customer_id,
            'customer_type' => $session->customer?->getMorphClass(),
        ];
    }

    /**
     * @return array<int, array{line_id: string, discount: int, tax_class: mixed, taxable_amount: int}>
     */
    private function buildTaxableItems(CheckoutSession $session): array
    {
        $taxableItems = [];

        foreach (CheckoutTaxSnapshot::lines($session, requireStableIds: true) as $line) {
            $cartItem = $line['cart'];
            $pricingItem = $line['pricing'];
            $attributes = is_array($cartItem['attributes'] ?? null) ? $cartItem['attributes'] : [];
            $isTaxable = (bool) ($attributes['is_taxable'] ?? $cartItem['is_taxable'] ?? $pricingItem['is_taxable'] ?? true);

            $taxableItems[] = [
                'line_id' => $line['line_id'],
                'discount' => $line['discount'],
                'tax_class' => $attributes['tax_class'] ?? $cartItem['tax_class'] ?? $pricingItem['tax_class'] ?? 'standard',
                'taxable_amount' => $isTaxable
                    ? max(0, $line['base'] - $line['discount'])
                    : 0,
            ];
        }

        return $taxableItems;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeBreakdown(TaxResultData $result, string $source, ?string $lineId = null): array
    {
        return array_map(
            fn (array $entry): array => array_merge($entry, ['source' => $source, 'line_id' => $lineId, 'included_in_price' => $result->includedInPrice]),
            $result->breakdown,
        );
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\CheckoutTaxProvider;
use Carbon\CarbonImmutable;

final class CalculateTaxStep extends AbstractCheckoutStep
{
    public function __construct(
        private readonly ?CheckoutTaxProvider $taxAdapter = null,
    ) {}

    public function getIdentifier(): string
    {
        return 'calculate_tax';
    }

    public function getName(): string
    {
        return 'Calculate Tax';
    }

    /**
     * @return array<string>
     */
    public function getDependencies(): array
    {
        return ['calculate_shipping'];
    }

    public function canSkip(CheckoutSession $session): bool
    {
        // Skip if tax package is not installed or disabled
        return $this->taxAdapter === null
            || ! config('checkout.integrations.tax.enabled', true);
    }

    public function handle(CheckoutSession $session): StepResult
    {
        if ($this->taxAdapter === null) {
            return $this->skipped('Tax calculation not available');
        }

        // Calculate tax based on shipping address/billing address
        $taxResult = $this->taxAdapter->calculateTax($session);

        $taxData = [
            'breakdown' => $taxResult['breakdown'] ?? [],
            'total' => $taxResult['total'],
            'included_total' => $taxResult['included_total'],
            'additional_total' => $taxResult['additional_total'],
            'lines' => $taxResult['lines'],
            'shipping_additional_tax' => $taxResult['shipping_additional_tax'],
            'tax_rate' => $taxResult['rate'] ?? 0,
            'taxable_amount' => $taxResult['taxable_amount'] ?? 0,
            'tax_exempt' => $taxResult['exempt'] ?? false,
            'calculated_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $taxTotal = $taxResult['additional_total'];

        CheckoutSessionStore::persistTotals($session, [
            'tax_data' => $taxData,
            'tax_total' => $taxTotal,
        ]);

        return $this->success('Tax calculated', [
            'tax_total' => $taxTotal,
            'tax_rate' => $taxResult['rate'] ?? 0,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\CheckoutShippingProvider;
use AIArmada\Orders\Support\CartLineSnapshot;
use Carbon\CarbonImmutable;

final class CalculateShippingStep extends AbstractCheckoutStep
{
    public function __construct(
        private readonly CheckoutShippingProvider $shippingAdapter,
    ) {}

    public function getIdentifier(): string
    {
        return 'calculate_shipping';
    }

    public function getName(): string
    {
        return 'Calculate Shipping';
    }

    /**
     * @return array<string>
     */
    public function getDependencies(): array
    {
        return ['calculate_pricing'];
    }

    public function canSkip(CheckoutSession $session): bool
    {
        // Skip if shipping integration is disabled
        if (! config('checkout.integrations.shipping.enabled', true)) {
            return true;
        }

        // Skip when no standalone item or package component requires shipping
        return $this->isShippingNotRequired($session);
    }

    /**
     * @return array<string, string>
     */
    public function validate(CheckoutSession $session): array
    {
        $errors = [];

        $shippingData = $session->shipping_data ?? [];

        if (config('checkout.integrations.shipping.require_selection', true)) {
            if ($session->selected_shipping_method === null && empty($shippingData)) {
                $errors['shipping'] = 'Shipping address is required';
            }
        }

        return $errors;
    }

    public function handle(CheckoutSession $session): StepResult
    {
        $shippingData = $session->shipping_data ?? [];

        if ($this->isShippingNotRequired($session)) {
            CheckoutSessionStore::persistTotals($session, [
                'shipping_total' => 0,
                'selected_shipping_method' => null,
                'shipping_data' => [
                    'not_required' => true,
                    'reason' => 'No shippable items',
                ],
            ]);

            return $this->success('Shipping not required for this order');
        }

        // Cart conditions are the source of truth for shipping.
        // Check if a shipping condition was already calculated by ShippingConditionProvider.
        $cartShipping = $this->getShippingFromCartSnapshot($session);

        if ($cartShipping !== null) {
            $shippingTotal = $cartShipping['value'];

            if ($this->hasCommittedFreeShippingVoucher($session)) {
                $shippingTotal = 0;
                $shippingData['free_shipping_voucher'] = true;
            }

            $shippingData = array_merge($shippingData, [
                'source' => 'cart_condition',
                'condition_name' => $cartShipping['name'],
                'carrier' => $cartShipping['carrier'] ?? null,
                'service' => $cartShipping['service'] ?? null,
                'estimated_days' => $cartShipping['estimated_days'] ?? null,
                'calculated_at' => CarbonImmutable::now()->toIso8601String(),
            ]);

            $selectedMethod = $cartShipping['carrier'] !== null
                ? ($cartShipping['carrier'] . '_' . ($cartShipping['service'] ?? 'standard'))
                : 'cart_condition';

            CheckoutSessionStore::persistTotals($session, [
                'shipping_data' => $shippingData,
                'shipping_total' => $shippingTotal,
                'selected_shipping_method' => $selectedMethod,
            ]);

            return $this->success('Shipping from cart condition', [
                'shipping_total' => $shippingTotal,
                'method' => $selectedMethod,
                'source' => 'cart_condition',
            ]);
        }

        // Fallback: calculate shipping via ShippingAdapter when no cart condition exists
        $rates = $this->shippingAdapter->getRates($session);

        if (empty($rates)) {
            return $this->failed('No shipping rates available', ['shipping' => 'No shipping methods available for your location']);
        }

        $selectedMethod = $session->selected_shipping_method;
        $selectedRate = null;

        if ($selectedMethod !== null) {
            $selectedRate = collect($rates)->firstWhere('method_id', $selectedMethod);
        }

        if ($selectedRate === null) {
            $selectedRate = collect($rates)->sortBy('rate')->first();
            $selectedMethod = $selectedRate['method_id'] ?? null;
        }

        if ($selectedRate === null) {
            return $this->failed('No shipping rates available', ['shipping' => 'No shipping methods available for your location']);
        }

        $shippingTotal = $selectedRate['rate'] ?? 0;

        if ($this->hasCommittedFreeShippingVoucher($session)) {
            $shippingTotal = 0;
            $shippingData['free_shipping_voucher'] = true;
        }

        $shippingData = array_merge($shippingData, [
            'source' => 'shipping_adapter',
            'available_rates' => $rates,
            'selected_rate' => $selectedRate,
            'calculated_at' => CarbonImmutable::now()->toIso8601String(),
        ]);

        if ($this->shippingAdapter->hasJntIntegration() && $this->shouldUseJnt($selectedRate)) {
            $jntData = $this->shippingAdapter->getJntShippingData($session, $selectedRate);
            $shippingData['jnt'] = $jntData;
        }

        CheckoutSessionStore::persistTotals($session, [
            'shipping_data' => $shippingData,
            'shipping_total' => $shippingTotal,
            'selected_shipping_method' => $selectedMethod,
        ]);

        return $this->success('Shipping calculated', [
            'shipping_total' => $shippingTotal,
            'method' => $selectedMethod,
            'rates_count' => count($rates),
            'source' => 'shipping_adapter',
        ]);
    }

    private function hasCommittedFreeShippingVoucher(CheckoutSession $session): bool
    {
        $allocations = $session->discount_data['allocations'] ?? [];
        $commitments = $session->discount_data['commitments'] ?? [];

        if (! is_array($allocations) || ! is_array($commitments)) {
            return false;
        }

        $allocatedCodes = [];

        foreach ($allocations as $allocation) {
            if (! is_array($allocation)
                || ($allocation['provider_key'] ?? null) !== 'vouchers'
                || data_get($allocation, 'meta.free_shipping') !== true) {
                continue;
            }

            $code = $allocation['code'] ?? null;

            if (is_string($code) && $code !== '') {
                $allocatedCodes[$code] = true;
            }
        }

        if ($allocatedCodes === []) {
            return false;
        }

        foreach ($commitments as $commitment) {
            if (! is_array($commitment)
                || ($commitment['provider_key'] ?? null) !== 'vouchers'
                || data_get($commitment, 'meta.free_shipping') !== true) {
                continue;
            }

            $token = $commitment['reservation_token'] ?? null;

            if (is_string($token) && isset($allocatedCodes[$token])) {
                return true;
            }
        }

        return false;
    }

    private function isShippingNotRequired(CheckoutSession $session): bool
    {
        $cartSnapshot = $session->cart_snapshot ?? [];
        $items = $cartSnapshot['items'] ?? [];

        // Check if all items are digital/non-physical. Composite lines are
        // judged by their actual components, not by the parent package flag.
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $line = CartLineSnapshot::fromArray($item);

            if ($line->hasComponents()) {
                foreach ($line->components as $component) {
                    if ($component['requires_shipping']) {
                        return false;
                    }
                }

                continue;
            }

            if ($line->requiresShipping) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extract shipping condition from cart snapshot if one exists.
     *
     * @return array{value: int, name: string, carrier: string|null, service: string|null, estimated_days: string|null}|null
     */
    private function getShippingFromCartSnapshot(CheckoutSession $session): ?array
    {
        $cartSnapshot = $session->cart_snapshot ?? [];
        $conditions = $cartSnapshot['conditions'] ?? [];

        foreach ($conditions as $condition) {
            $type = $condition['type'] ?? null;

            if ($type === 'shipping') {
                $attributes = $condition['attributes'] ?? [];

                return [
                    'value' => (int) ($condition['value'] ?? 0),
                    'name' => $condition['name'] ?? 'shipping',
                    'carrier' => $attributes['carrier'] ?? null,
                    'service' => $attributes['service'] ?? null,
                    'estimated_days' => $attributes['estimated_days'] ?? null,
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function shouldUseJnt(array $rate): bool
    {
        $carrier = $rate['carrier'] ?? '';

        return mb_strtolower($carrier) === 'jnt' || str_contains(mb_strtolower($carrier), 'j&t');
    }
}

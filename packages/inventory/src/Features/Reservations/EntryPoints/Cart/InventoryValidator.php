<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations\EntryPoints\Cart;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Contracts\CartValidationResult;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Runtime\CartValidatorInterface;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\CartStockValidationQuery;

/**
 * Validates cart items against inventory availability.
 *
 * Used during checkout to ensure all items are in stock
 * and can be fulfilled.
 */
final readonly class InventoryValidator implements CartValidatorInterface
{
    private const string VALIDATOR_TYPE = 'inventory';

    private const int PRIORITY = 10;

    public function __construct(
        private InventoryAllocationService $allocationService
    ) {}

    /**
     * Validate the entire cart for inventory availability.
     *
     * Composite lines validate their actual component demand, and demand for
     * the same inventory model is combined across composite and standalone
     * lines before comparing it with available stock.
     */
    public function validateCart(Cart $cart): CartValidationResult
    {
        $errors = [];
        $metadata = [];

        if ($this->allowsBackorder()) {
            return CartValidationResult::valid();
        }

        foreach ($this->demandIssues($cart) as $itemId => $issue) {
            $errors[$itemId] = $issue['message'];
            $metadata[$itemId] = $issue['metadata'];
        }

        if (count($errors) > 0) {
            $count = count($errors);

            return CartValidationResult::invalid(
                message: "{$count} item(s) have insufficient inventory",
                errors: $errors,
                metadata: ['items' => $metadata]
            );
        }

        return CartValidationResult::valid();
    }

    /**
     * Validate a specific cart item for inventory availability.
     *
     * The item's own demand is merged with every other cart line that targets
     * the same actual inventory model before the availability check.
     */
    public function validateItem(CartItem $item, Cart $cart): CartValidationResult
    {
        if ($this->allowsBackorder()) {
            return CartValidationResult::valid();
        }

        $issues = $this->demandIssues($cart, $item);
        $issue = $issues[$item->id] ?? null;

        if ($issue === null) {
            return CartValidationResult::valid();
        }

        return CartValidationResult::invalid(
            message: $issue['message'],
            metadata: $issue['metadata']
        );
    }

    /**
     * @return array<string, array{message: string, metadata: array<string, mixed>}>
     */
    private function demandIssues(Cart $cart, ?CartItem $include = null): array
    {
        $issues = [];
        $result = (new CartStockValidationQuery($this->allocationService))->validate($cart, $include);

        foreach ($result['issues'] as $itemId => $issue) {
            $name = $issue['name'];
            $available = $issue['available'];
            $requested = $issue['requested'];

            $issues[$itemId] = [
                'message' => "Insufficient inventory for {$name}. Available: {$available}, Requested: {$requested}",
                'metadata' => [
                    'item_id' => $itemId,
                    'item_name' => $name,
                    'available_quantity' => $available,
                    'requested_quantity' => $requested,
                    'shortfall' => $requested - $available,
                ],
            ];
        }

        return $issues;
    }

    private function allowsBackorder(): bool
    {
        return (bool) config('inventory.cart.allow_backorder', false);
    }

    /**
     * Get the validator type identifier.
     */
    public function getType(): string
    {
        return self::VALIDATOR_TYPE;
    }

    /**
     * Get the priority for validation order.
     * Inventory validation runs early (priority 10).
     */
    public function getPriority(): int
    {
        return self::PRIORITY;
    }
}

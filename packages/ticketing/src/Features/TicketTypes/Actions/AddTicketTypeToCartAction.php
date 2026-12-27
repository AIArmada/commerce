<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Ticketing\Enums\TicketTypeStatus;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Support\HolderAttributesValidator;
use AIArmada\Ticketing\Support\Integration\TicketingIntegration;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final readonly class AddTicketTypeToCartAction
{
    public function __construct(private AutoAddRequiredTicketBundlesAction $bundles) {}

    private const array RESERVED_ATTRIBUTE_KEYS = [
        'purchasable_type',
        'purchasable_id',
        'code',
        'participants',
        'inventoryable_type',
        'inventoryable_id',
        'bundle_source',
        'bundle_parent_line_id',
        'bundle_ticket_type_id',
        'bundle_ticket_type_product_id',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $extraAttributes
     */
    public function handle(
        Cart $cart,
        TicketType $ticketType,
        int $quantity = 1,
        array $participants = [],
        array $extraAttributes = [],
        bool $skipQuotaValidation = false,
    ): CartItem {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity must be at least 1.');
        }

        $ticketType = TicketType::query()->whereKey($ticketType->getKey())->firstOrFail();

        $rawStatus = $ticketType->getAttribute('status');
        $status = $rawStatus instanceof TicketTypeStatus ? $rawStatus->value : $rawStatus;

        if ($status !== TicketTypeStatus::Active->value || $ticketType->isHidden()) {
            throw new InvalidArgumentException(sprintf(
                'Ticket type "%s" is not available for purchase.',
                $ticketType->name,
            ));
        }

        $existingItem = $cart->has($ticketType->getKey())
            ? $cart->get($ticketType->getKey())
            : null;

        $existingQuantity = $existingItem !== null ? $existingItem->quantity : 0;
        if ($quantity > PHP_INT_MAX - $existingQuantity) {
            throw new InvalidArgumentException('Ticket quantity exceeds the supported range.');
        }

        $totalQuantity = $existingQuantity + $quantity;

        if ($ticketType->min_quantity !== null && $totalQuantity < $ticketType->min_quantity) {
            throw new InvalidArgumentException(sprintf(
                'Minimum quantity for "%s" is %d.',
                $ticketType->name,
                $ticketType->min_quantity,
            ));
        }

        $inventoryConfigured = $this->inventoryConfigured($ticketType);
        $mergedAttributes = $this->buildAttributes(
            $ticketType,
            $participants,
            $extraAttributes,
            $existingItem,
            $inventoryConfigured,
        );

        if ($ticketType->max_quantity !== null && $totalQuantity > $ticketType->max_quantity) {
            throw new InvalidArgumentException(sprintf(
                'Maximum quantity for "%s" is %d (you have %d in cart).',
                $ticketType->name,
                $ticketType->max_quantity,
                $existingQuantity,
            ));
        }

        $issuanceMaxQuantity = (int) config('ticketing.issuance.max_quantity', 500);

        if ($totalQuantity > $issuanceMaxQuantity) {
            throw new InvalidArgumentException(sprintf(
                'Maximum quantity for "%s" is %d (you have %d in cart).',
                $ticketType->name,
                $issuanceMaxQuantity,
                $existingQuantity,
            ));
        }

        if ($ticketType->sales_starts_at !== null && CarbonImmutable::now()->isBefore($ticketType->sales_starts_at)) {
            throw new InvalidArgumentException(sprintf(
                'Sales for "%s" have not started yet.',
                $ticketType->name,
            ));
        }

        if ($ticketType->sales_ends_at !== null && CarbonImmutable::now()->isAfter($ticketType->sales_ends_at)) {
            throw new InvalidArgumentException(sprintf(
                'Sales for "%s" have ended.',
                $ticketType->name,
            ));
        }

        if (! $skipQuotaValidation && $inventoryConfigured) {
            if (! $ticketType->hasInventory($totalQuantity)) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is sold out or has insufficient stock.',
                    $ticketType->name,
                ));
            }
        }

        $cartItem = $this->addOrUpdateCartItem($cart, $ticketType, $totalQuantity, $mergedAttributes);

        if (TicketingIntegration::productsAvailable()) {
            $this->bundles->handle($cart, $ticketType);
        }

        return $cartItem;
    }

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $extraAttributes
     * @return array<string, mixed>
     */
    private function buildAttributes(
        TicketType $ticketType,
        array $participants,
        array $extraAttributes,
        ?CartItem $existingItem,
        bool $inventoryConfigured,
    ): array {
        $collisions = array_intersect(array_keys($extraAttributes), self::RESERVED_ATTRIBUTE_KEYS);

        if ($collisions !== []) {
            throw new InvalidArgumentException(sprintf(
                'Extra attributes must not override reserved keys: %s.',
                implode(', ', $collisions),
            ));
        }

        $mergedParticipants = $participants;

        if ($existingItem !== null) {
            $existingParticipants = $existingItem->getAttribute('participants');
            if (is_array($existingParticipants) && $existingParticipants !== []) {
                $mergedParticipants = array_merge($existingParticipants, $participants);
            }
        }

        $this->validateParticipants($mergedParticipants);

        $attributes = [
            'purchasable_type' => $ticketType->getMorphClass(),
            'purchasable_id' => $ticketType->getKey(),
            'code' => $ticketType->code,
            'participants' => $mergedParticipants,
        ];

        if ($inventoryConfigured) {
            $attributes['inventoryable_type'] = $ticketType->getMorphClass();
            $attributes['inventoryable_id'] = (string) $ticketType->getKey();
        }

        return array_merge($attributes, $extraAttributes);
    }

    /** @param array<int, mixed> $participants */
    private function validateParticipants(array $participants): void
    {
        $maxParticipants = (int) config('ticketing.cart.max_participants', 100);

        if (count($participants) > $maxParticipants) {
            throw new InvalidArgumentException(sprintf(
                'Too many participants: %d exceeds the maximum of %d.',
                count($participants),
                $maxParticipants,
            ));
        }

        foreach ($participants as $participant) {
            if (! is_array($participant)) {
                throw new InvalidArgumentException('Each participant must be an array of holder attributes.');
            }

            HolderAttributesValidator::validateAttributes($participant);
        }
    }

    private function inventoryConfigured(TicketType $ticketType): bool
    {
        return TicketingIntegration::inventoryAvailable()
            && class_exists(InventoryLevel::class)
            && $ticketType->inventoryLevels()->exists();
    }

    /** @param array<string, mixed> $attributes */
    private function addOrUpdateCartItem(
        Cart $cart,
        TicketType $ticketType,
        int $totalQuantity,
        array $attributes,
    ): CartItem {
        if ($cart->has($ticketType->getKey())) {
            $updated = $cart->update($ticketType->getKey(), [
                'quantity' => ['value' => $totalQuantity],
                'name' => $ticketType->name,
                'price' => $ticketType->price ?? 0,
                'attributes' => $attributes,
            ]);

            if ($updated !== null) {
                return $updated;
            }
        }

        $item = $cart->add(
            id: $ticketType->getKey(),
            name: $ticketType->name,
            price: $ticketType->price ?? 0,
            quantity: $totalQuantity,
            attributes: $attributes,
            associatedModel: $ticketType,
        );

        if (! $item instanceof CartItem) {
            throw new LogicException('Adding a single ticket type must return a cart item.');
        }

        return $item;
    }
}

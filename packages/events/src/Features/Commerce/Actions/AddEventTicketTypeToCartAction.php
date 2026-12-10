<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Models\CartItem;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\EventCartDriver;
use AIArmada\Events\Data\EventCartLineData;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Ticketing\Enums\TicketTypeStatus;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class AddEventTicketTypeToCartAction
{
    public function __construct(
        private EventCartDriver $cartDriver,
        private TicketTypeApi $ticketTypes,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $extraAttributes
     */
    public function handle(
        Cart $cart,
        Model $ticketType,
        int $quantity = 1,
        array $participants = [],
        array $extraAttributes = [],
        bool $skipQuotaValidation = false,
    ): void {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity must be at least 1.');
        }

        $status = $ticketType->getAttribute('status');
        $statusValue = $status instanceof TicketTypeStatus ? $status->value : (string) $status;

        if ($statusValue !== TicketTypeStatus::Active->value || $this->ticketTypes->ticketTypeIsHidden((string) $ticketType->getKey())) {
            throw new InvalidArgumentException(sprintf(
                'Ticket type "%s" is not available for purchase.',
                $ticketType->getAttribute('name'),
            ));
        }

        $existingItem = $cart->has($ticketType->getKey())
            ? $cart->get($ticketType->getKey())
            : null;

        $existingQuantity = $existingItem instanceof CartItem ? $existingItem->quantity : 0;
        $totalQuantity = $existingQuantity + $quantity;

        if ($ticketType->getAttribute('min_quantity') !== null && $totalQuantity < (int) $ticketType->getAttribute('min_quantity')) {
            throw new InvalidArgumentException(sprintf(
                'Minimum quantity for "%s" is %d.',
                $ticketType->getAttribute('name'),
                $ticketType->getAttribute('min_quantity'),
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

        if ($ticketType->getAttribute('max_quantity') !== null && $totalQuantity > (int) $ticketType->getAttribute('max_quantity')) {
            throw new InvalidArgumentException(sprintf(
                'Maximum quantity for "%s" is %d (you have %d in cart).',
                $ticketType->getAttribute('name'),
                $ticketType->getAttribute('max_quantity'),
                $existingQuantity,
            ));
        }

        $salesStartsAt = $ticketType->getAttribute('sales_starts_at');

        if ($salesStartsAt instanceof CarbonImmutable && CarbonImmutable::now()->isBefore($salesStartsAt)) {
            throw new InvalidArgumentException(sprintf(
                'Sales for "%s" have not started yet.',
                $ticketType->getAttribute('name'),
            ));
        }

        $salesEndsAt = $ticketType->getAttribute('sales_ends_at');

        if ($salesEndsAt instanceof CarbonImmutable && CarbonImmutable::now()->isAfter($salesEndsAt)) {
            throw new InvalidArgumentException(sprintf(
                'Sales for "%s" have ended.',
                $ticketType->getAttribute('name'),
            ));
        }

        if (! $skipQuotaValidation && $inventoryConfigured) {
            if (! $this->ticketTypes->ticketTypeHasInventory((string) $ticketType->getKey(), $totalQuantity)) {
                throw new InvalidArgumentException(sprintf(
                    '"%s" is sold out or has insufficient stock.',
                    $ticketType->getAttribute('name'),
                ));
            }
        }

        $this->cartDriver->addLine($cart, new EventCartLineData(
            ticketTypeId: (string) $ticketType->getKey(),
            name: (string) $ticketType->getAttribute('name'),
            price: (int) $ticketType->getAttribute('price'),
            quantity: $totalQuantity,
            attributes: $mergedAttributes,
            associatedClass: ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass()),
            associatedId: (string) $ticketType->getKey(),
        ));

        $this->cartDriver->addRequiredBundles($cart, (string) $ticketType->getKey());
    }

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $extraAttributes
     * @return array<string, mixed>
     */
    private function buildAttributes(
        Model $ticketType,
        array $participants,
        array $extraAttributes,
        ?CartItem $existingItem,
        bool $inventoryConfigured,
    ): array {
        $mergedParticipants = $participants;

        if ($existingItem instanceof CartItem) {
            $existingParticipants = $existingItem->getAttribute('participants');

            if (is_array($existingParticipants) && $existingParticipants !== []) {
                $mergedParticipants = array_merge($existingParticipants, $participants);
            }
        }

        $scopeIds = EventTicketScope::ids($ticketType);

        $attributes = [
            'purchasable_type' => ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass()),
            'purchasable_id' => $ticketType->getKey(),
            'ticket_type_id' => $ticketType->getKey(),
            'event_id' => $scopeIds['event_id'],
            'event_occurrence_id' => $scopeIds['event_occurrence_id'],
            'event_session_id' => $scopeIds['event_session_id'],
            'code' => $ticketType->getAttribute('code'),
            'participants' => $mergedParticipants,
        ];

        if ($inventoryConfigured) {
            $attributes['inventoryable_type'] = $ticketType->getMorphClass();
            $attributes['inventoryable_id'] = (string) $ticketType->getKey();
        }

        return array_merge($extraAttributes, $attributes);
    }

    private function inventoryConfigured(Model $ticketType): bool
    {
        return $this->ticketTypes->ticketTypeHasInventoryLevels((string) $ticketType->getKey());
    }
}
